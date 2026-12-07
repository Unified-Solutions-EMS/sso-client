<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use Unified\SsoClient\Release\ReleaseChannel;
use Unified\SsoClient\Release\ScheduleGuard;

/**
 * A tiny scheduled closure writes the time every minute; the health
 * endpoint reads it back. Keyed by channel because stable and beta share
 * one cache (and beta never schedules, so its answer is "not expected").
 */
final class SchedulerHeartbeat
{
    public const EVENT_NAME = 'sso:health-heartbeat';

    public static function key(): string
    {
        return 'sso:health:scheduler:'.ReleaseChannel::current();
    }

    public static function beat(): void
    {
        try {
            Cache::put(self::key(), time(), 86400);
        } catch (Throwable $e) {
            try {
                Log::warning('SchedulerHeartbeat: could not write the heartbeat.', ['exception' => $e::class]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * @return array{ok: bool|null, expected: bool, last_heartbeat_at: string|null, seconds_since: int|null, overdue: bool|null}
     */
    public static function status(): array
    {
        $expected = (bool) config('sso.health.scheduler_heartbeat', true) && ScheduleGuard::allowsSchedule();

        if (! $expected) {
            return ['ok' => null, 'expected' => false, 'last_heartbeat_at' => null, 'seconds_since' => null, 'overdue' => null];
        }

        $last = Cache::get(self::key());
        $last = is_numeric($last) ? (int) $last : null;
        $since = $last === null ? null : max(0, time() - $last);
        $overdue = $since === null || $since > (int) config('sso.health.scheduler_overdue_seconds', 180);

        return [
            'ok' => ! $overdue,
            'expected' => true,
            'last_heartbeat_at' => $last === null ? null : gmdate('Y-m-d\TH:i:s\Z', $last),
            'seconds_since' => $since,
            'overdue' => $overdue,
        ];
    }
}
