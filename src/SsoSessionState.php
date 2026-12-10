<?php

namespace Unified\SsoClient;

use Illuminate\Support\Facades\Session;

class SsoSessionState
{
    public const KEY_ACCESS_TOKEN = 'sso_access_token';

    public const KEY_REFRESH_TOKEN = 'sso_refresh_token';

    public const KEY_TOKEN_EXPIRES_AT = 'sso_token_expires_at';

    public const KEY_SSO_USER_ID = 'sso_user_id';

    public const KEY_SELECTED_COMPANY_ID = 'selected_company_id';

    public const KEY_OAUTH_STATE = 'sso_oauth_state';

    public const KEY_CODE_VERIFIER = 'sso_code_verifier';

    public const KEY_INTENDED_URL = 'sso_intended_url';

    public const KEY_TOKEN_LAST_VALIDATED_AT = 'sso_token_last_validated_at';

    /**
     * The staff member behind an impersonated sign-in: their SSO user id
     * (SSO's /api/user `impersonator.id`, DEV-112). Apps, Sentry tagging and
     * the Assistant proxy only ask whether it is set.
     */
    public const KEY_IMPERSONATOR_ID = 'impersonator_id';

    public const KEY_IMPERSONATOR_STAFF_ROLES = 'sso_impersonator_staff_roles';

    public const KEY_CALLBACK_FAILURES = 'sso_callback_failures';

    public const KEY_CALLBACK_FAILED_AT = 'sso_callback_failed_at';

    public function storeTokens(string $accessToken, ?string $refreshToken, int $expiresIn): void
    {
        Session::put(self::KEY_ACCESS_TOKEN, $accessToken);
        Session::put(self::KEY_TOKEN_EXPIRES_AT, now()->addSeconds($expiresIn)->timestamp);

        if ($refreshToken) {
            Session::put(self::KEY_REFRESH_TOKEN, $refreshToken);
        }
    }

    public function getAccessToken(): ?string
    {
        return Session::get(self::KEY_ACCESS_TOKEN);
    }

    public function getRefreshToken(): ?string
    {
        return Session::get(self::KEY_REFRESH_TOKEN);
    }

    public function isTokenExpired(): bool
    {
        $expiresAt = Session::get(self::KEY_TOKEN_EXPIRES_AT);

        if (! $expiresAt) {
            return true;
        }

        // Consider expired 60 seconds early to avoid edge cases
        return now()->timestamp >= ($expiresAt - 60);
    }

    public function storeSsoUserId(int|string $userId): void
    {
        Session::put(self::KEY_SSO_USER_ID, $userId);
    }

    public function getSsoUserId(): int|string|null
    {
        return Session::get(self::KEY_SSO_USER_ID);
    }

    public function storeSelectedCompanyId(int|string $companyId): void
    {
        Session::put(self::KEY_SELECTED_COMPANY_ID, $companyId);
    }

    public function getSelectedCompanyId(): int|string|null
    {
        return Session::get(self::KEY_SELECTED_COMPANY_ID);
    }

    /**
     * Record (or clear, with null) the staff member behind this sign-in, from
     * SSO's /api/user `impersonator` block.
     *
     * @param  array{id?: mixed, staffRoles?: mixed}|null  $impersonator
     */
    public function storeImpersonator(?array $impersonator): void
    {
        $id = $impersonator['id'] ?? null;

        if (! is_int($id) && ! (is_string($id) && $id !== '')) {
            Session::forget([self::KEY_IMPERSONATOR_ID, self::KEY_IMPERSONATOR_STAFF_ROLES]);

            return;
        }

        $roles = $impersonator['staffRoles'] ?? [];

        Session::put(self::KEY_IMPERSONATOR_ID, $id);
        Session::put(self::KEY_IMPERSONATOR_STAFF_ROLES, is_array($roles) ? array_values(array_filter($roles, 'is_string')) : []);
    }

    public function isImpersonating(): bool
    {
        return Session::has(self::KEY_IMPERSONATOR_ID);
    }

    /**
     * @return list<string>
     */
    public function impersonatorStaffRoles(): array
    {
        $roles = Session::get(self::KEY_IMPERSONATOR_STAFF_ROLES, []);

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }

    /**
     * Whether the person signed in is being impersonated by Unified staff, so
     * a staff-only tool can open for the staff member while the app still
     * acts as the person (their agency, their chart access).
     */
    public function impersonatorIsStaff(): bool
    {
        return $this->isImpersonating() && $this->impersonatorStaffRoles() !== [];
    }

    public function storeOAuthState(string $state, string $codeVerifier): void
    {
        Session::put(self::KEY_OAUTH_STATE, $state);
        Session::put(self::KEY_CODE_VERIFIER, $codeVerifier);
    }

    public function getOAuthState(): ?string
    {
        return Session::get(self::KEY_OAUTH_STATE);
    }

    public function getCodeVerifier(): ?string
    {
        return Session::get(self::KEY_CODE_VERIFIER);
    }

    /**
     * Read the pending OAuth state and PKCE verifier, clearing both in the
     * same step.
     *
     * The pair authorizes exactly one trip through the callback: the state
     * authenticates that one redirect back from SSO, and the verifier unlocks
     * the single authorization code that redirect carried. Leaving them in the
     * session after the trip is what let a replayed callback URL pass the state
     * check and go on to re-redeem a spent code (UNI-438).
     *
     * @return array{state: ?string, code_verifier: ?string}
     */
    public function consumeOAuthState(): array
    {
        return [
            'state' => Session::pull(self::KEY_OAUTH_STATE),
            'code_verifier' => Session::pull(self::KEY_CODE_VERIFIER),
        ];
    }

    public function storeIntendedUrl(string $url): void
    {
        Session::put(self::KEY_INTENDED_URL, $url);
    }

    public function pullIntendedUrl(?string $default = '/'): string
    {
        return Session::pull(self::KEY_INTENDED_URL, $default);
    }

    public function markTokenValidated(): void
    {
        Session::put(self::KEY_TOKEN_LAST_VALIDATED_AT, now()->timestamp);
    }

    public function getLastValidatedAt(): ?int
    {
        return Session::get(self::KEY_TOKEN_LAST_VALIDATED_AT);
    }

    public function needsServerValidation(?int $intervalSeconds = null): bool
    {
        // Default to 5 seconds: short enough to detect a revoked token almost
        // immediately (e.g. after the user logged out of SSO and a different
        // user logged in on the same browser), long enough to dedupe rapid
        // Livewire bursts within a single user interaction.
        $intervalSeconds = $intervalSeconds ?? (int) config('sso.validation_interval_seconds', 5);

        $lastValidated = Session::get(self::KEY_TOKEN_LAST_VALIDATED_AT);

        if (! $lastValidated) {
            return true;
        }

        return now()->timestamp >= ($lastValidated + $intervalSeconds);
    }

    /**
     * Count one failed trip through the SSO callback and return the running
     * total. Failures older than the window start a fresh count, so an
     * occasional hiccup never accumulates into a tripped breaker.
     */
    public function recordCallbackFailure(?int $windowSeconds = null): int
    {
        $windowSeconds ??= (int) config('sso.callback_failure_window_seconds', 120);

        $lastFailedAt = (int) Session::get(self::KEY_CALLBACK_FAILED_AT, 0);
        $withinWindow = $lastFailedAt > 0 && (now()->timestamp - $lastFailedAt) <= $windowSeconds;

        $failures = ($withinWindow ? (int) Session::get(self::KEY_CALLBACK_FAILURES, 0) : 0) + 1;

        Session::put(self::KEY_CALLBACK_FAILURES, $failures);
        Session::put(self::KEY_CALLBACK_FAILED_AT, now()->timestamp);

        return $failures;
    }

    public function clearCallbackFailures(): void
    {
        Session::forget([self::KEY_CALLBACK_FAILURES, self::KEY_CALLBACK_FAILED_AT]);
    }

    public function forget(): void
    {
        // Preserve selected_company_id — it's app state set during login,
        // not an SSO token concern. Clearing it breaks company-scoped queries
        // when token refresh fails transiently.
        Session::forget([
            self::KEY_ACCESS_TOKEN,
            self::KEY_REFRESH_TOKEN,
            self::KEY_TOKEN_EXPIRES_AT,
            self::KEY_SSO_USER_ID,
            self::KEY_OAUTH_STATE,
            self::KEY_CODE_VERIFIER,
            self::KEY_INTENDED_URL,
            self::KEY_TOKEN_LAST_VALIDATED_AT,
        ]);
    }
}
