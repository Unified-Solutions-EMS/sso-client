<?php

namespace Unified\SsoClient\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Unified\SsoClient\Concerns\SyncsCompanyRoles;
use Unified\SsoClient\Models\SsoSessionAction;
use Unified\SsoClient\SsoSessionState;

/**
 * Drain pending session actions for the current user. Webhooks from
 * SSO write rows in `sso_session_actions`; this middleware reads them
 * on the user's next request and applies the side effects.
 *
 * Three action kinds today:
 *   - force_logout: end the local session and go back through the SSO
 *     redirect. SSO already told every app; it is never sent to SSO's own
 *     sign-out again (see endLocalSession()).
 *   - set_company: SSO impersonation said "this user should now be
 *     scoped to company X" — we update selected_company_id and load the
 *     correct company-scoped roles.
 *   - reload_roles: SSO changed the user's role in company X. A session
 *     with X selected rewrites Spatie's roles for X before the request
 *     runs, or, when the change was No access, signs out of this app and
 *     goes back through the SSO redirect so the callback picks a company
 *     the person can still use. These rows are not deleted when applied:
 *     each session remembers the highest one it has seen, so every open
 *     session (other browsers, other instances) applies the change once.
 *   - switch_company: the person used Switch to Training or Switch to Live
 *     in SSO (DEV-423). Kept like reload_roles: every session still on the
 *     account they left moves to the new one on its next page, once, and
 *     loads its roles there through the app's own loadRolesForCompany().
 *
 * Runs only on authenticated requests; unauthenticated traffic has
 * nothing to apply. Safe to register in the global `web` group.
 */
class EnforceSsoSessionActions
{
    /** Unix time the callback signed this session in; a sign-out issued before it is not for this session. */
    public const SESSION_SIGNED_IN_AT = 'sso_signed_in_at';

    /** Highest reload_roles action id this session has already applied. */
    public const SESSION_ROLES_SEEN_ID = 'sso_roles_seen_action_id';

    /** Highest switch_company action id this session has already looked at. */
    public const SESSION_SWITCH_SEEN_ID = 'sso_switch_seen_action_id';

    public function __construct(protected SsoSessionState $sessionState) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $userId = (int) Auth::id();

        SsoSessionAction::query()
            ->where('user_id', $userId)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->delete();

        $actions = SsoSessionAction::query()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get();

        if ($actions->isEmpty()) {
            return $next($request);
        }

        $signedInAt = (int) $request->session()->get(self::SESSION_SIGNED_IN_AT, 0);
        $rolesSeenId = (int) $request->session()->get(self::SESSION_ROLES_SEEN_ID, 0);
        $switchSeenId = (int) $request->session()->get(self::SESSION_SWITCH_SEEN_ID, 0);
        $forceLogout = false;
        $setCompanyId = null;
        $roleChanges = [];
        $switch = null;

        foreach ($actions as $action) {
            if ($action->action === SsoSessionAction::ACTION_SWITCH_COMPANY) {
                if ((int) $action->getKey() > $switchSeenId) {
                    $switch = $action;
                }

                continue;
            }

            if ($action->action === SsoSessionAction::ACTION_RELOAD_ROLES) {
                if ((int) $action->getKey() > $rolesSeenId) {
                    $roleChanges[] = $action;
                }

                continue;
            }

            if ($action->action === SsoSessionAction::ACTION_FORCE_LOGOUT) {
                $issuedAt = strtotime((string) ($action->payload['issued_at'] ?? '')) ?: null;

                if ($issuedAt === null) {
                    // Nothing to compare a sign-in time with, so the first
                    // session that sees it ends and uses it up.
                    $forceLogout = true;
                    $action->delete();

                    continue;
                }

                // A dated sign-out is kept until it expires and every session
                // decides from its own sign-in time (DEV-788): one signed in
                // before it ends, one signed in after it stays. Deleting it
                // here left the person's other sessions (the beta address,
                // another browser) signed in on the agency they had left.
                if ($signedInAt === 0 || $issuedAt >= $signedInAt) {
                    $forceLogout = true;
                }

                continue;
            }

            if ($action->action === SsoSessionAction::ACTION_SET_COMPANY) {
                $setCompanyId = (int) ($action->payload['company_id'] ?? 0);
            }

            $action->delete();
        }

        if ($forceLogout) {
            return $this->endLocalSession($request);
        }

        if ($setCompanyId !== null && $setCompanyId > 0) {
            $this->sessionState->storeSelectedCompanyId($setCompanyId);

            $user = Auth::user();
            if ($user && method_exists($user, 'loadRolesForCompany')) {
                $user->loadRolesForCompany($setCompanyId);
            }
        }

        $switched = false;

        if ($switch !== null && $this->isPageLoad($request)) {
            $switched = $this->applySwitch($request, $switch, $signedInAt);
        }

        if ($roleChanges !== [] && $this->applyRoleChanges($request, $roleChanges, ($setCompanyId !== null && $setCompanyId > 0) || $switched)) {
            return $this->leaveCompany($request);
        }

        if ($switched && $request->headers->has('X-Inertia')) {
            // The training banner is drawn by the server around the Inertia
            // root, so the page has to load in full to show the new account.
            return response('', 409)->header('X-Inertia-Location', $request->fullUrl());
        }

        return $next($request);
    }

    /**
     * Only a page the person opens moves the session: a GET for a full page
     * or an Inertia visit. A background call (a poll, a JSON fetch) or a form
     * sent from a page still showing the old account leaves it alone, so
     * nothing is saved into an account the person was not looking at.
     */
    protected function isPageLoad(Request $request): bool
    {
        return $request->isMethod('GET') && ($request->headers->has('X-Inertia') || ! $request->expectsJson());
    }

    /**
     * Move this session to the account the person switched to, when it is
     * still on the account they left, was signed in before the switch, and
     * the person still belongs to the new account here. Roles load first, so
     * a failure leaves the session where it was and the move is tried again
     * on the next page. Returns true when the session moved.
     */
    protected function applySwitch(Request $request, SsoSessionAction $switch, int $signedInAt): bool
    {
        $toId = (int) ($switch->payload['company_id'] ?? 0);
        $fromId = (int) ($switch->payload['from_company_id'] ?? 0);
        $switchedAt = strtotime((string) ($switch->payload['switched_at'] ?? '')) ?: null;
        $selectedId = $this->sessionState->getSelectedCompanyId();

        $applies = $toId > 0
            && $fromId > 0
            && (string) $selectedId === (string) $fromId
            && ($signedInAt === 0 || $switchedAt === null || $signedInAt <= $switchedAt)
            && DB::table('company_user')->where('user_id', Auth::id())->where('company_id', $toId)->exists();

        if (! $applies) {
            $request->session()->put(self::SESSION_SWITCH_SEEN_ID, (int) $switch->getKey());

            return false;
        }

        try {
            $user = Auth::user();

            if ($user && method_exists($user, 'loadRolesForCompany')) {
                $user->loadRolesForCompany($toId);
            }
        } catch (\Throwable $e) {
            Log::warning('SSO session: could not load roles for the account the person switched to, staying put', [
                'user_id' => Auth::id(),
                'company_id' => $toId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $this->sessionState->storeSelectedCompanyId($toId);

        if ((string) $request->session()->get('impersonated_company_id') === (string) $fromId) {
            $request->session()->put('impersonated_company_id', $toId);
        }

        $request->session()->put(self::SESSION_SWITCH_SEEN_ID, (int) $switch->getKey());

        return true;
    }

    /**
     * End this app's session and go back through the SSO redirect, with the
     * page the person wanted as `intended`.
     *
     * Never through SSO's own `/auth/logout`. The instruction came from SSO:
     * the sign-out it describes has already happened there and every app has
     * been told. Sending the browser to `/auth/logout` again ended whatever
     * SSO session it had by then, including one the person had started since,
     * revoked every token and queued a fresh sign-out in every app. Each app
     * that still held an older session then did the same on its first click,
     * so one sign-out cost a new sign-in per app (2026-11-28). The SSO
     * redirect signs the person straight back in when their SSO session is
     * alive and shows the sign-in page when it is not.
     */
    protected function endLocalSession(Request $request): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $intended = $request->isMethod('GET') ? $request->fullUrl() : url('/');

        return redirect()->to(config('sso.routes.redirect', '/auth/sso/redirect').'?intended='.urlencode($intended));
    }

    /**
     * Apply the role changes this session has not seen yet. Only a change for
     * the company this session has selected matters: Spatie holds the roles
     * of that one company, and a change elsewhere is picked up by the company
     * switch that would select it. Returns true when the person no longer has
     * access to the selected company.
     *
     * Fail open: if the reload throws, the request goes ahead with the roles
     * it had (today's behavior) and the change is tried again on the next
     * request.
     *
     * @param  list<SsoSessionAction>  $changes
     */
    protected function applyRoleChanges(Request $request, array $changes, bool $rolesJustLoaded): bool
    {
        $selectedCompanyId = (int) $this->sessionState->getSelectedCompanyId();
        $highestId = max(array_map(static fn (SsoSessionAction $action): int => (int) $action->getKey(), $changes));
        $reload = false;
        $removed = false;

        foreach ($changes as $change) {
            if ($selectedCompanyId <= 0 || (int) ($change->payload['company_id'] ?? 0) !== $selectedCompanyId) {
                continue;
            }

            $removed = (bool) ($change->payload['removed'] ?? false);
            $reload = ! $removed;
        }

        if ($reload && ! $rolesJustLoaded) {
            try {
                $this->reloadRoles(Auth::user(), $selectedCompanyId);
            } catch (\Throwable $e) {
                Log::warning('SSO session: could not reload roles after a role change, keeping the current ones', [
                    'user_id' => Auth::id(),
                    'company_id' => $selectedCompanyId,
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        }

        $request->session()->put(self::SESSION_ROLES_SEEN_ID, $highestId);

        return $removed;
    }

    /**
     * An app that overrides loadRolesForCompany() keeps its own loading; the
     * package trait's copy is swapped for refreshRolesForCompany(), which
     * leaves the app-wide permission cache alone.
     */
    protected function reloadRoles(mixed $user, int $companyId): void
    {
        if (! $user || ! method_exists($user, 'loadRolesForCompany')) {
            return;
        }

        $ownLoader = (new \ReflectionMethod($user, 'loadRolesForCompany'))->getFileName()
            !== (new \ReflectionClass(SyncsCompanyRoles::class))->getFileName();

        if (! $ownLoader && method_exists($user, 'refreshRolesForCompany')) {
            $user->refreshRolesForCompany($companyId);

            return;
        }

        $user->loadRolesForCompany($companyId);
    }

    /**
     * The person was set to No access for the company this session has
     * selected. Sign out of this app only (never SSO itself, so an
     * impersonating staff member keeps their own SSO session) and go back
     * through the SSO redirect: SSO answers from its live session and the
     * callback selects a company the person can still use, or shows the
     * no-access page when there is none. The removed company is dropped
     * from the session so nothing here keeps reading it meanwhile, and the
     * session keeps the seen marker so the trip back does not bounce again.
     */
    protected function leaveCompany(Request $request): Response
    {
        $removedCompanyId = $this->sessionState->getSelectedCompanyId();

        Auth::logout();
        $this->sessionState->forget();
        $request->session()->forget(SsoSessionState::KEY_SELECTED_COMPANY_ID);

        if ((string) $request->session()->get('impersonated_company_id') === (string) $removedCompanyId) {
            $request->session()->forget('impersonated_company_id');
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->to(config('sso.routes.redirect', '/auth/sso/redirect').'?intended='.urlencode($request->fullUrl()));
    }
}
