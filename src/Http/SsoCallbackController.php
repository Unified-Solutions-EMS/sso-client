<?php

namespace Unified\SsoClient\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Unified\SsoClient\Contracts\SsoUserSynchronizerContract;
use Unified\SsoClient\Exceptions\SsoClientException;
use Unified\SsoClient\Middleware\EnforceSsoSessionActions;
use Unified\SsoClient\Models\SsoSessionAction;
use Unified\SsoClient\SsoClient;
use Unified\SsoClient\SsoSessionState;
use Unified\SsoClient\SsoSingleFlight;
use Unified\SsoClient\SsoUserSynchronizer;

class SsoCallbackController extends Controller
{
    public function __construct(
        protected SsoClient $ssoClient,
        protected SsoSessionState $sessionState,
        protected SsoUserSynchronizerContract $synchronizer,
        protected SsoSingleFlight $singleFlight,
    ) {}

    /**
     * Redirect to the SSO authorization page.
     */
    public function redirect(Request $request)
    {
        // Store intended URL for post-login redirect
        $intendedUrl = $request->query('intended', url('/dashboard'));
        $this->sessionState->storeIntendedUrl($intendedUrl);

        $auth = $this->ssoClient->buildAuthorizeUrl();

        $this->sessionState->storeOAuthState($auth['state'], $auth['code_verifier']);

        return redirect()->away($auth['url']);
    }

    /**
     * Handle the OAuth callback from the SSO server.
     */
    public function callback(Request $request)
    {
        // Verify state to prevent CSRF. Consuming the state (and the verifier
        // that travels with it) is what makes this callback URL single-use: a
        // browser that re-navigates to it — an iOS Safari tab restore, a back
        // button, a reload — finds nothing to match against and starts a fresh
        // login instead of re-redeeming an authorization code SSO has already
        // spent and revoked (UNI-438).
        ['state' => $expectedState, 'code_verifier' => $codeVerifier] = $this->sessionState->consumeOAuthState();

        if (! $expectedState || $request->query('state') !== $expectedState) {
            Log::warning('SSO callback: state mismatch', [
                'expected' => $expectedState ? substr($expectedState, 0, 8).'...' : 'null',
                'received' => $request->query('state') ? substr($request->query('state'), 0, 8).'...' : 'null',
            ]);

            // A state mismatch loops exactly like a sync failure does when the
            // session cannot hold the state it just wrote: login redirects out,
            // SSO answers immediately from its own live session, and the state
            // is gone again on the way back.
            return $this->failCallback('Sign in failed. Please try again.');
        }

        // Consuming the state stops a SEQUENTIAL replay, and only that. Two
        // callbacks that overlap both read the session before either one's
        // write lands, so both find the state intact and both go on to redeem
        // the same authorization code — the winner gets tokens, the loser gets
        // 400 invalid_grant, and prod showed exactly that shape: a successful
        // token issued one to three seconds before every logged failure
        // (UNI-438, reopened). The claim below is a single conditional write in
        // the shared cache, so it settles the race no matter which instance
        // each request landed on.
        if (! $this->singleFlight->claimOAuthState($expectedState)) {
            Log::info('SSO callback: a concurrent request is already redeeming this state, standing down');

            // Not a fault. A duplicate callback is ordinary browser behaviour,
            // so this exits without reporting an exception and without counting
            // toward the loop breaker. Login is the safe landing: SSO answers it
            // from its own live session, so the user still ends up inside.
            return redirect()->route('login');
        }

        $code = $request->query('code');

        if (! $code) {
            Log::warning('SSO callback: no authorization code received', [
                'error' => $request->query('error'),
                'error_description' => $request->query('error_description'),
            ]);

            return $this->failCallback('Sign in was cancelled or failed.');
        }

        try {
            // Exchange code for tokens
            $tokens = $this->ssoClient->exchangeCode($code, (string) $codeVerifier);

            // Fetch user profile from SSO
            $payload = $this->ssoClient->fetchUser($tokens['access_token']);

            if (SsoUserSynchronizer::deniesAppAccess($payload)) {
                return $this->refuseNoAccess($request, $payload);
            }

            // Synchronize user/company/roles into local database
            [$user, $company] = $this->synchronizer->synchronize($payload);

            if (! $user) {
                Log::error('SSO callback: synchronizer returned no user');

                return $this->failCallback('We could not finish setting up your account. Please contact support.');
            }

            // Capture the post-login redirect target BEFORE any session reset
            // below. The intended URL was stored on the prior /redirect request
            // (e.g. an impersonation deep link to /university/my-training), and
            // session()->invalidate() on the user-switch path would otherwise
            // wipe it, silently dropping the user on the default /dashboard.
            $intendedUrl = $this->sessionState->pullIntendedUrl('/dashboard');

            // If a different user was previously logged into this browser
            // session (e.g. user A logged out of SSO and user B is now coming
            // through callback on the same browser, or an admin opening a
            // downstream app while impersonating), wipe the old session
            // entirely before logging the new user in. Otherwise stale
            // session keys from the previous user can leak across the
            // boundary.
            $previousAuthId = Auth::id();
            if ($previousAuthId !== null && (int) $previousAuthId !== (int) $user->id) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            } else {
                // Always rotate the session id on login to prevent fixation.
                $request->session()->regenerate();
            }

            // Log in locally
            Auth::login($user, true);

            // A dated "signed out of SSO" instruction stays for the person's
            // other sessions; the sign-in time stamped below is what keeps it
            // from ending this one (DEV-788). One with no date cannot be
            // compared, so it goes now: applying it would sign this person
            // straight out again and lose where they were going.
            SsoSessionAction::query()
                ->where('user_id', $user->id)
                ->where('action', SsoSessionAction::ACTION_FORCE_LOGOUT)
                ->get()
                ->filter(static fn (SsoSessionAction $action): bool => ! strtotime((string) ($action->payload['issued_at'] ?? '')))
                ->each
                ->delete();
            $request->session()->put(EnforceSsoSessionActions::SESSION_SIGNED_IN_AT, now()->getTimestamp());

            // The trip completed: forget any earlier failures so a later
            // unrelated hiccup starts from zero.
            $this->sessionState->clearCallbackFailures();

            // Store tokens AFTER the session reset — storing before would put
            // them in the about-to-be-invalidated session, leaving the freshly
            // logged-in user with no SSO tokens on the user-switch path.
            $this->sessionState->storeTokens(
                $tokens['access_token'],
                $tokens['refresh_token'] ?? null,
                $tokens['expires_in'] ?? 3600,
            );

            // Store SSO user ID and selected company in session
            $this->sessionState->storeSsoUserId($payload['user']['id'] ?? $user->id);

            if ($company) {
                $this->sessionState->storeSelectedCompanyId($company->id);
            } else {
                // SSO's selected agency is not one this person can use here.
                // A session kept from an earlier sign-in must not go on
                // showing the agency it had: it starts as a first sign-in
                // does, with none selected (DEV-788).
                $this->forgetSelectedCompany($request);
            }

            // Staff behind an impersonated sign-in (SSO sends null otherwise,
            // which also clears one left from an earlier sign-in).
            $impersonator = $payload['impersonator'] ?? null;
            $this->sessionState->storeImpersonator(is_array($impersonator) ? $impersonator : null);

            // Load company-scoped roles if the user model supports it
            if ($company && method_exists($user, 'loadRolesForCompany')) {
                $user->loadRolesForCompany($company->id);
            }

            return redirect()->to($intendedUrl);

        } catch (\Throwable $e) {
            // A revoked or expired code is not an application fault — it is
            // the tail end of a duplicate callback that slipped past the
            // claims above, or a code that aged out while the request sat in
            // a queue. The authorize flow re-issues instantly from SSO's live
            // session, so the user lands inside without noticing; reporting
            // it only feeds Sentry noise (UNI-539). It still counts toward
            // the loop breaker so a deterministic invalid_grant loop breaks.
            if ($e instanceof SsoClientException && $e->isInvalidGrant()) {
                Log::info('SSO callback: grant already spent or revoked, restarting the authorize flow', [
                    'message' => $e->getMessage(),
                ]);

                return $this->failCallback('Sign in failed. Please try again.');
            }

            Log::error('SSO callback error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->failCallback('Sign in failed. Please try again.', $e);
        }
    }

    protected function forgetSelectedCompany(Request $request): void
    {
        $previousCompanyId = $this->sessionState->getSelectedCompanyId();

        if ($previousCompanyId === null) {
            return;
        }

        $request->session()->forget(SsoSessionState::KEY_SELECTED_COMPANY_ID);

        if ((string) $request->session()->get('impersonated_company_id') === (string) $previousCompanyId) {
            $request->session()->forget('impersonated_company_id');
        }
    }

    /**
     * The person signed in to SSO but has "No access" to this app in every
     * agency they belong to. Their memberships here are removed (the same sync
     * a sign-in runs, which drops companies without access), any session this
     * browser already holds for this app is ended, and a plain page says why.
     * Not a failure: it is not counted toward the loop breaker and does not
     * redirect, so SSO cannot bounce the browser straight back here.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function refuseNoAccess(Request $request, array $payload)
    {
        $this->synchronizer->synchronize($payload);

        if (Auth::check()) {
            Auth::logout();
        }
        $this->sessionState->forget();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $this->sessionState->clearCallbackFailures();

        Log::info('SSO callback: user has no access to this app in any of their agencies', [
            'sso_user_id' => $payload['user']['id'] ?? null,
            'app_slug' => config('sso.app_slug'),
        ]);

        return response()->view('sso::no-access', [
            'appName' => (string) config('app.name'),
            'dashboardUrl' => rtrim((string) config('sso.base_url'), '/').'/dashboard',
        ], 403);
    }

    /**
     * End a failed callback without setting up an invisible redirect loop.
     *
     * Bouncing to the login route re-enters the SSO flow, and SSO answers
     * instantly from its own still-valid session, so any failure that repeats
     * deterministically (UNI-416: a company link collision thrown inside the
     * sync transaction) becomes ERR_TOO_MANY_REDIRECTS with nothing in Sentry
     * and only the app log to show for it.
     *
     * So: report the exception, count consecutive failures, and once the
     * counter trips render a real error page instead of redirecting. The
     * counter clears on the next success and ages out of its own window.
     *
     * Edge case worth naming: if the session store itself is what is broken,
     * the counter cannot persist either and the breaker never trips. That is
     * accepted. The counter is a loop breaker, not a session repair — the
     * state-mismatch branch above is the signal for that failure mode.
     */
    protected function failCallback(string $userMessage, ?\Throwable $e = null)
    {
        if ($e !== null) {
            // Hand the exception to the app's handler so Sentry sees it. The
            // old code only wrote to the log, which is why the loop went
            // unnoticed for as long as it did.
            report($e);
        }

        $failures = $this->sessionState->recordCallbackFailure();
        $threshold = (int) config('sso.callback_failure_threshold', 3);

        if ($failures < $threshold) {
            return redirect()->route('login')->with('error', $userMessage);
        }

        Log::error('SSO callback: consecutive failures tripped the loop breaker', [
            'failures' => $failures,
            'threshold' => $threshold,
        ]);

        return response()->view('sso::sign-in-failed', ['message' => $userMessage], 500);
    }

    /**
     * Log out locally and redirect to SSO logout.
     */
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $this->sessionState->forget();

        $redirectUri = url('/login');
        $logoutUrl = $this->ssoClient->buildLogoutUrl($redirectUri);

        return redirect()->away($logoutUrl);
    }
}
