<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * `GET /api/internal/health` (CORE_APP_API_KEY). Always 200 with JSON: an
 * unhealthy app says so in the body (`ok: false` and the failing blocks),
 * so the caller never confuses "the app is sick" with "the endpoint broke".
 */
class HealthController
{
    public function __invoke(): JsonResponse
    {
        try {
            $report = app(HealthReport::class)->build();
        } catch (Throwable) {
            $report = [
                'app_slug' => (string) config('sso.app_slug', ''),
                'ok' => false,
                'error' => 'The health report could not be built.',
                'time' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }

        return response()->json($report, 200, ['Cache-Control' => 'no-store']);
    }
}
