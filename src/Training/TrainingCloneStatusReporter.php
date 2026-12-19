<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Unified\SsoClient\Trial\TrialSeedStatusReporter;

/**
 * Tells SSO how this app's part of a training clone ended (DEV-415), the
 * way {@see TrialSeedStatusReporter} reports a trial
 * seed: `POST {SSO_BASE_URL}/api/internal/companies/{training}/training-clone-status`
 * (CORE_APP_API_KEY) with `{app_slug, clone_id, status, counts?, reason?}`.
 * Best effort: a missing config, an unreachable SSO or an error answer is
 * logged and swallowed.
 */
class TrainingCloneStatusReporter
{
    public const CLONED = 'cloned';

    public const FAILED = 'failed';

    /**
     * @param  array<string, array{copied: int, already_copied: int, left_out: int}>  $counts
     */
    public function report(int|string $trainingSsoCompanyId, ?string $cloneId, string $status, array $counts = [], ?string $reason = null): void
    {
        $baseUrl = rtrim((string) config('sso.base_url'), '/');
        $apiKey = (string) (config('app.core_api_key') ?: config('security.token'));
        $appSlug = (string) config('sso.app_slug');

        if ($baseUrl === '' || $apiKey === '' || $appSlug === '') {
            Log::warning('Training clone: cannot report the clone status, SSO_BASE_URL, CORE_APP_API_KEY or SSO_APP_SLUG is not set', [
                'sso_company_id' => $trainingSsoCompanyId,
                'status' => $status,
            ]);

            return;
        }

        $url = $baseUrl.'/api/internal/companies/'.rawurlencode((string) $trainingSsoCompanyId).'/training-clone-status';
        $body = array_filter([
            'app_slug' => $appSlug,
            'clone_id' => $cloneId,
            'status' => $status,
            'counts' => $counts === [] ? null : $counts,
            'reason' => $reason,
        ], fn (mixed $value): bool => $value !== null);

        try {
            $response = Http::withToken($apiKey)->acceptJson()->timeout(10)->post($url, $body);

            if (! $response->successful()) {
                Log::warning('Training clone: SSO refused the clone status', [
                    'sso_company_id' => $trainingSsoCompanyId,
                    'status' => $status,
                    'http_status' => $response->status(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Training clone: could not report the clone status', [
                'sso_company_id' => $trainingSsoCompanyId,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
