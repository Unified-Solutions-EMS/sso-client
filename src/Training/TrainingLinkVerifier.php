<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Asks SSO, before a `training.clone` touches anything, whether the named
 * company really is a training account of the named main agency (DEV-415):
 * `GET {SSO_BASE_URL}/api/internal/companies/{training}/training-link`
 * (CORE_APP_API_KEY) -> `{company_id, training_for_company_id}`.
 *
 * Fail closed: missing config, SSO unreachable, an error answer, an answer
 * about another company or a link to another agency all refuse the clone.
 * Never throws.
 */
class TrainingLinkVerifier
{
    public const CONFIRMED = 'confirmed';

    public const NOT_CONFIGURED = 'sso_not_configured';

    public const UNREACHABLE = 'sso_unreachable';

    public const NOT_LINKED = 'not_a_training_account_of_main';

    public function verify(int|string $trainingSsoCompanyId, int|string $mainSsoCompanyId): string
    {
        $baseUrl = rtrim((string) config('sso.base_url'), '/');
        $apiKey = (string) config('app.core_api_key');

        if ($baseUrl === '' || $apiKey === '') {
            return self::NOT_CONFIGURED;
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout((int) config('sso.timeout', 10))
                ->get($baseUrl.'/api/internal/companies/'.rawurlencode((string) $trainingSsoCompanyId).'/training-link');
        } catch (\Throwable $e) {
            Log::warning('Training clone verification: SSO unreachable', [
                'sso_company_id' => $trainingSsoCompanyId,
                'error' => $e->getMessage(),
            ]);

            return self::UNREACHABLE;
        }

        if (! $response->successful()) {
            Log::warning('Training clone verification: SSO returned an error response', [
                'sso_company_id' => $trainingSsoCompanyId,
                'status' => $response->status(),
            ]);

            return self::UNREACHABLE;
        }

        $companyId = $response->json('company_id');
        $mainId = $response->json('training_for_company_id');

        return self::sameId($companyId, $trainingSsoCompanyId) && self::sameId($mainId, $mainSsoCompanyId)
            ? self::CONFIRMED
            : self::NOT_LINKED;
    }

    private static function sameId(mixed $value, int|string $expected): bool
    {
        return (is_int($value) || (is_string($value) && $value !== '')) && (string) $value === (string) $expected;
    }
}
