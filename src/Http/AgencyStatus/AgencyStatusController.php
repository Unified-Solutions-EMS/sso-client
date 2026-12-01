<?php

namespace Unified\SsoClient\Http\AgencyStatus;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Unified\SsoClient\Contracts\AgencyStatusProvider;

class AgencyStatusController extends Controller
{
    public function __invoke(string $ssoCompanyId): JsonResponse
    {
        if (! app()->bound(AgencyStatusProvider::class)) {
            return $this->unreported((string) config('sso.app_slug'));
        }

        $provider = app(AgencyStatusProvider::class);

        try {
            return response()->json(
                $provider->build($ssoCompanyId)->toArray()
            );
        } catch (\Throwable $e) {
            Log::error('agency-status build failed', [
                'app' => $provider->appSlug(),
                'sso_company_id' => $ssoCompanyId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'app_slug' => $provider->appSlug(),
                'is_active' => false,
                'last_activity_at' => null,
                'active_user_count' => 0,
                'app_version' => (string) config('app.version', 'unknown'),
                'health' => AgencyStatusHealth::down('Internal error computing status')->toArray(),
                'depends_on' => [],
                'extension' => [],
            ], 500);
        }
    }

    /**
     * 501, not 200: a 200 with is_active=false would tell SSO the company is
     * not provisioned here, which this app has not said. SSO's readers treat a
     * non-2xx as "status unknown", which is the truth.
     */
    private function unreported(string $appSlug): JsonResponse
    {
        return response()->json([
            'app_slug' => $appSlug,
            'is_active' => false,
            'last_activity_at' => null,
            'active_user_count' => 0,
            'app_version' => (string) config('app.version', 'unknown'),
            'health' => AgencyStatusHealth::unknown('This app does not report agency status (no AgencyStatusProvider is bound).')->toArray(),
            'depends_on' => [],
            'extension' => [],
        ], 501);
    }
}
