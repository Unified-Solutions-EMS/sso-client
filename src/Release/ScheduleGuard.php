<?php

declare(strict_types=1);

namespace Unified\SsoClient\Release;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Throwable;
use Unified\SsoClient\Security\Facades\SecurityEvents;

/**
 * Which release channels may run scheduled work.
 *
 * Beta shares production's database, queues and cache, so a scheduler
 * switched on there would run every scheduled entry against production
 * data from the release candidate's code, on top of stable's own runs.
 * Alpha has its own database but runs nothing scheduled either, unless an
 * app says so. `sso.release.schedule_channels` (default `['stable']`) is
 * the list; on any other channel `schedule:run` and `schedule:work` find
 * nothing due (ChannelGuardedSchedule) and the package registers none of
 * its own entries. `schedule:list` and code that reads `events()` see the
 * schedule as before.
 *
 * Backstop: an unset APP_CHANNEL reads as stable, so a beta deployment that
 * lost the variable would otherwise run everything. When the channel reads
 * stable but `app.url`'s host carries a channel marker
 * (`sso.release.channel_host_markers`, default `-alpha.` and `-beta.`, the
 * platform's naming for channel sites), nothing scheduled runs and the
 * mismatch is reported once per process (log + security event). Production
 * hosts never carry a marker.
 */
final class ScheduleGuard
{
    public const DEFAULT_CHANNELS = [ReleaseChannel::STABLE];

    public const DEFAULT_HOST_MARKERS = ['-alpha.', '-beta.'];

    public const MISMATCH_EVENT = 'release.channel_host_mismatch';

    private static bool $mismatchReported = false;

    private static bool $installFailureReported = false;

    /**
     * Whether this deployment may run scheduled work. Never throws: when it
     * cannot tell, it answers as a stable deployment with no backstop would
     * (the app's own guard in routes/console.php still applies).
     */
    public static function allowsSchedule(): bool
    {
        try {
            if (! in_array(ReleaseChannel::current(), self::channels(), true)) {
                return false;
            }

            $marker = self::mismatchedHostMarker();

            if ($marker !== null) {
                self::reportMismatch($marker);

                return false;
            }

            return true;
        } catch (Throwable) {
            return self::safeCurrent() === ReleaseChannel::STABLE;
        }
    }

    /** @return list<string> */
    public static function channels(): array
    {
        $configured = config('sso.release.schedule_channels', self::DEFAULT_CHANNELS);

        if (! is_array($configured)) {
            return self::DEFAULT_CHANNELS;
        }

        $channels = [];

        foreach ($configured as $channel) {
            $channel = strtolower(trim((string) $channel));

            if (in_array($channel, ReleaseChannel::DEPLOYMENTS, true)) {
                $channels[] = $channel;
            }
        }

        return array_values(array_unique($channels));
    }

    /** @return list<string> */
    public static function hostMarkers(): array
    {
        $configured = config('sso.release.channel_host_markers', self::DEFAULT_HOST_MARKERS);

        if (! is_array($configured)) {
            return self::DEFAULT_HOST_MARKERS;
        }

        return array_values(array_filter(
            array_map(fn (mixed $marker): string => strtolower(trim((string) $marker)), $configured),
            fn (string $marker): bool => $marker !== '',
        ));
    }

    /**
     * The marker found in `app.url`'s host while the channel reads stable,
     * or null when the two agree (or the channel is set to alpha or beta,
     * which is then trusted as written).
     */
    public static function mismatchedHostMarker(): ?string
    {
        if (ReleaseChannel::current() !== ReleaseChannel::STABLE) {
            return null;
        }

        $host = parse_url((string) config('app.url', ''), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host).'.';

        foreach (self::hostMarkers() as $marker) {
            if (str_contains($host, $marker)) {
                return $marker;
            }
        }

        return null;
    }

    /**
     * Swaps the resolved schedule for one that finds nothing due on a
     * channel that may not schedule. Fails safe: if the copy cannot be made
     * the original schedule is returned and the failure logged once.
     */
    public static function guard(Schedule $schedule): Schedule
    {
        if ($schedule instanceof ChannelGuardedSchedule) {
            return $schedule;
        }

        try {
            return ChannelGuardedSchedule::fromSchedule($schedule);
        } catch (Throwable $e) {
            self::reportInstallFailure($e);

            return $schedule;
        }
    }

    public static function reportInstallFailure(Throwable $e): void
    {
        if (self::$installFailureReported) {
            return;
        }

        self::$installFailureReported = true;

        try {
            Log::warning('ScheduleGuard: could not install the release-channel schedule guard; the schedule runs unguarded.', [
                'exception' => $e::class,
            ]);
        } catch (Throwable) {
        }
    }

    private static function reportMismatch(string $marker): void
    {
        if (self::$mismatchReported) {
            return;
        }

        self::$mismatchReported = true;

        $context = ['channel' => ReleaseChannel::STABLE, 'host_marker' => $marker];

        try {
            Log::warning('ScheduleGuard: APP_CHANNEL reads stable but the app address carries a channel marker; nothing scheduled runs until APP_CHANNEL is set.', $context);
        } catch (Throwable) {
        }

        try {
            SecurityEvents::warning(self::MISMATCH_EVENT, $context);
        } catch (Throwable) {
        }
    }

    private static function safeCurrent(): ?string
    {
        try {
            return ReleaseChannel::current();
        } catch (Throwable) {
            return null;
        }
    }

    public static function flush(): void
    {
        self::$mismatchReported = false;
        self::$installFailureReported = false;
    }
}
