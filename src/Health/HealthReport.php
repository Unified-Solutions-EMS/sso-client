<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

use Illuminate\Contracts\Foundation\Application;
use Throwable;
use Unified\SsoClient\Release\ReleaseChannel;

/**
 * Builds the `GET /api/internal/health` answer.
 *
 * Each check runs inside its own try/catch and is timed against its own
 * limit; a failure or an overrun becomes `{ok: false, error: <fixed
 * sentence>}`. Checks run one after another (PHP has no way to stop a
 * blocking call from outside), so the limits are measured, not enforced:
 * the database check gets a real one-second connect timeout, and once the
 * overall budget is spent the remaining checks are reported as not run.
 * The cheap checks run first and storage (a network write on a bucket)
 * last. No exception message, value, hostname or user id is ever returned.
 */
class HealthReport
{
    public const ERRORS = [
        'database' => 'The database did not answer.',
        'cache' => 'The cache did not answer.',
        'queues' => 'The queue sizes could not be read.',
        'failed_jobs' => 'The failed jobs could not be read.',
        'scheduler' => 'The scheduler heartbeat could not be read.',
        'slow_queries' => 'The slow query totals could not be read.',
        'storage' => 'The default disk could not write, read and delete a test file.',
    ];

    public const TIMED_OUT = 'The check took longer than its time limit.';

    public const OUT_OF_BUDGET = 'Not checked: the time budget ran out.';

    public const DATABASE_DOWN = 'Not checked: the database did not answer.';

    public function __construct(private readonly Application $app, private readonly HealthChecks $checks) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $started = hrtime(true);
        $budgetMs = (float) config('sso.health.budget_ms', 2000);
        $timeoutMs = (float) config('sso.health.check_timeout_ms', 500);

        $report = $this->identity();
        $results = [];

        $plan = [
            'database' => [fn () => $this->checks->database(), $timeoutMs, false],
            'cache' => [fn () => $this->checks->cache(), $timeoutMs, false],
            'queues' => [fn () => $this->checks->queues(), $timeoutMs, $this->queueUsesDatabase()],
            'failed_jobs' => [fn () => $this->checks->failedJobs(), $timeoutMs, true],
            'scheduler' => [fn () => $this->checks->scheduler(), $timeoutMs, false],
            'slow_queries' => [fn () => $this->checks->slowQueries(), $timeoutMs, false],
            'storage' => [fn () => $this->checks->storage(), (float) config('sso.health.storage_timeout_ms', 1000), false],
        ];

        foreach ($plan as $name => [$check, $limit, $needsDatabase]) {
            if (HealthChecks::since($started) >= $budgetMs) {
                $results[$name] = ['ok' => false, 'error' => self::OUT_OF_BUDGET];
            } elseif ($needsDatabase && ($results['database']['ok'] ?? null) === false) {
                $results[$name] = ['ok' => false, 'error' => self::DATABASE_DOWN];
            } else {
                $results[$name] = $this->run($name, $check, $limit);
            }
        }

        $report['ok'] = ! in_array(false, array_map(fn (?array $result): ?bool => $result['ok'] ?? null, $results), true);
        $report['duration_ms'] = HealthChecks::since($started);

        return $report + $results;
    }

    /** @return array<string, mixed> */
    public function identity(): array
    {
        return [
            'app_slug' => (string) config('sso.app_slug', ''),
            'channel' => self::safely(fn (): string => ReleaseChannel::current(), ReleaseChannel::STABLE),
            'version' => self::version(),
            'environment' => self::safely(fn (): string => (string) $this->app->environment(), null),
            'php' => PHP_VERSION,
            'laravel' => self::safely(fn (): string => $this->app->version(), null),
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param  callable(): (array<string, mixed>|null)  $check
     * @return array<string, mixed>|null
     */
    private function run(string $name, callable $check, float $limitMs): ?array
    {
        $started = hrtime(true);

        try {
            $fields = $check();
        } catch (Throwable) {
            return ['ok' => false, 'error' => self::ERRORS[$name], 'latency_ms' => HealthChecks::since($started)];
        }

        $latency = HealthChecks::since($started);

        if ($fields === null) {
            return null;
        }

        if ($latency > $limitMs) {
            return ['ok' => false, 'error' => self::TIMED_OUT, 'latency_ms' => $latency];
        }

        return array_merge(['ok' => true, 'latency_ms' => $latency], $fields);
    }

    private function queueUsesDatabase(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'database';
    }

    private static function version(): ?string
    {
        foreach ([config('sso.health.version'), config('sentry.release')] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @param  T  $fallback
     * @return T
     */
    private static function safely(callable $read, mixed $fallback): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
