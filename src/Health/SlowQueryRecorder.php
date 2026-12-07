<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Throwable;
use Unified\SsoClient\Release\ReleaseChannel;
use WeakMap;

/**
 * Exact counts of slow queries, independent of Sentry's sampling.
 *
 * The listener runs on every query in every app, so below the threshold it
 * does one float comparison and returns. A slow query is normalized
 * (SqlNormalizer: no values, ever) and added to an in-memory buffer; the
 * buffer is written to the cache once, when the request, command or job
 * ends (or after FLUSH_AFTER slow queries in a long-running process), into
 * an hourly slot keyed by release channel. Each slot keeps at most
 * `sso.health.slow_query_max_statements` statements; the smallest by total
 * time are folded into an `other` total so the overall count stays exact.
 * The health endpoint merges the last 24 slots. Nothing here ever throws.
 */
final class SlowQueryRecorder
{
    /** Upper bounds (ms) of the histogram used for the approximate p95; one overflow bucket follows. */
    public const BUCKETS = [100, 250, 500, 750, 1000, 1500, 2000, 3000, 5000, 7500, 10000, 20000, 30000, 60000];

    public const WINDOW_HOURS = 24;

    public const FLUSH_AFTER = 50;

    public float $thresholdMs;

    /** @var array<string, array{sql: string, context: string, count: int, total_ms: float, max_ms: float, buckets: array<int, int>}> */
    private array $buffer = [];

    private int $buffered = 0;

    private int $overflowCount = 0;

    private float $overflowMs = 0.0;

    private bool $flushing = false;

    private ?Job $job = null;

    private ?string $command = null;

    /** @var WeakMap<object, true> */
    private WeakMap $terminatingRegistered;

    public function __construct(float $thresholdMs, private readonly int $maxStatements = 200)
    {
        $this->thresholdMs = $thresholdMs;
        $this->terminatingRegistered = new WeakMap;
    }

    public static function register(Dispatcher $events): ?self
    {
        if (! config('sso.health.slow_queries', true)) {
            return null;
        }

        $recorder = new self(
            (float) config('sso.health.slow_query_ms', 500),
            max(1, (int) config('sso.health.slow_query_max_statements', 200)),
        );

        $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($recorder): void {
            if ($query->time >= $recorder->thresholdMs) {
                $recorder->record($query);
            }
        });

        $events->listen(JobProcessing::class, static fn (JobProcessing $event) => $recorder->enterJob($event->job));
        $events->listen([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class], static fn () => $recorder->leaveJob());
        $events->listen(CommandStarting::class, static fn (CommandStarting $event) => $recorder->enterCommand($event->command));
        $events->listen(CommandFinished::class, static fn () => $recorder->leaveCommand());

        return $recorder;
    }

    public function enterJob(Job $job): void
    {
        $this->job = $job;
    }

    public function leaveJob(): void
    {
        $this->flush();
        $this->job = null;
    }

    public function enterCommand(?string $command): void
    {
        $this->command = $command;
    }

    public function leaveCommand(): void
    {
        $this->flush();
        $this->command = null;
    }

    public function record(QueryExecuted $query): void
    {
        if ($this->flushing) {
            return;
        }

        try {
            $sql = SqlNormalizer::normalize($query->sql, $this->driverOf($query));
            $context = $this->context();
            $key = md5($context."\n".$sql);
            $time = (float) $query->time;

            if (isset($this->buffer[$key])) {
                $entry = &$this->buffer[$key];
                $entry['count']++;
                $entry['total_ms'] += $time;
                $entry['max_ms'] = max($entry['max_ms'], $time);
                $entry['buckets'][self::bucketFor($time)] = ($entry['buckets'][self::bucketFor($time)] ?? 0) + 1;
                unset($entry);
            } elseif (count($this->buffer) < $this->maxStatements) {
                $this->buffer[$key] = [
                    'sql' => $sql,
                    'context' => $context,
                    'count' => 1,
                    'total_ms' => $time,
                    'max_ms' => $time,
                    'buckets' => [self::bucketFor($time) => 1],
                ];
            } else {
                $this->overflowCount++;
                $this->overflowMs += $time;
            }

            $this->buffered++;
            $this->flushAtTheEnd();

            if ($this->buffered >= self::FLUSH_AFTER) {
                $this->flush();
            }
        } catch (Throwable) {
        }
    }

    /**
     * Writes the buffer into the current hour's slot. Kept in memory when
     * the slot is locked by another process for over a second, so a
     * long-running worker tries again at its next flush.
     */
    public function flush(): void
    {
        if ($this->buffered === 0 || $this->flushing) {
            return;
        }

        $this->flushing = true;

        try {
            $key = self::slotKey(time());
            $cache = Cache::store();
            $lock = $cache->getStore() instanceof LockProvider ? $cache->getStore()->lock($key.':lock', 5) : null;

            if ($lock !== null && ! $lock->block(1)) {
                return;
            }

            try {
                $slot = $cache->get($key);
                $slot = self::mergeInto(is_array($slot) ? $slot : self::emptySlot(), $this->buffer, $this->overflowCount, $this->overflowMs, $this->maxStatements);
                $cache->put($key, $slot, (self::WINDOW_HOURS + 1) * 3600);
            } finally {
                $lock?->release();
            }

            $this->buffer = [];
            $this->buffered = 0;
            $this->overflowCount = 0;
            $this->overflowMs = 0.0;
        } catch (Throwable) {
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * The last 24 hourly slots, merged: the top statements by total time
     * and the exact overall count.
     *
     * @return array{threshold_ms: float, window_hours: int, total_count: int, total_ms: float, distinct_statements: int, top: list<array<string, mixed>>}
     */
    public static function report(int $top = 20): array
    {
        $now = time();
        $keys = [];

        for ($hour = 0; $hour < self::WINDOW_HOURS; $hour++) {
            $keys[] = self::slotKey($now - $hour * 3600);
        }

        $merged = self::emptySlot();

        foreach (Cache::many($keys) as $slot) {
            if (is_array($slot) && isset($slot['statements'], $slot['other'])) {
                $merged = self::mergeInto($merged, $slot['statements'], (int) $slot['other']['count'], (float) $slot['other']['total_ms'], PHP_INT_MAX);
            }
        }

        $statements = array_values($merged['statements']);
        usort($statements, fn (array $a, array $b): int => $b['total_ms'] <=> $a['total_ms']);

        $totalCount = $merged['other']['count'] + array_sum(array_column($statements, 'count'));
        $totalMs = $merged['other']['total_ms'] + array_sum(array_column($statements, 'total_ms'));

        return [
            'threshold_ms' => (float) config('sso.health.slow_query_ms', 500),
            'window_hours' => self::WINDOW_HOURS,
            'total_count' => $totalCount,
            'total_ms' => round($totalMs, 1),
            'distinct_statements' => count($statements),
            'top' => array_map(fn (array $entry): array => [
                'sql' => $entry['sql'],
                'context' => $entry['context'],
                'count' => $entry['count'],
                'total_ms' => round($entry['total_ms'], 1),
                'avg_ms' => round($entry['total_ms'] / max(1, $entry['count']), 1),
                'max_ms' => round($entry['max_ms'], 1),
                'p95_ms' => self::p95($entry['buckets'], $entry['count'], $entry['max_ms']),
            ], array_slice($statements, 0, $top)),
        ];
    }

    public static function slotKey(int $timestamp): string
    {
        return 'sso:health:slow-queries:'.ReleaseChannel::current().':'.gmdate('YmdH', $timestamp);
    }

    /**
     * @param  array{statements: array<string, array<string, mixed>>, other: array{count: int, total_ms: float}}  $slot
     * @param  array<string, array<string, mixed>>  $entries
     * @return array{statements: array<string, array<string, mixed>>, other: array{count: int, total_ms: float}}
     */
    private static function mergeInto(array $slot, array $entries, int $otherCount, float $otherMs, int $maxStatements): array
    {
        foreach ($entries as $key => $entry) {
            if (! isset($slot['statements'][$key])) {
                $slot['statements'][$key] = $entry;

                continue;
            }

            $existing = &$slot['statements'][$key];
            $existing['count'] += $entry['count'];
            $existing['total_ms'] += $entry['total_ms'];
            $existing['max_ms'] = max($existing['max_ms'], $entry['max_ms']);

            foreach ($entry['buckets'] as $bucket => $count) {
                $existing['buckets'][$bucket] = ($existing['buckets'][$bucket] ?? 0) + $count;
            }

            unset($existing);
        }

        $slot['other']['count'] += $otherCount;
        $slot['other']['total_ms'] += $otherMs;

        if (count($slot['statements']) > $maxStatements) {
            uasort($slot['statements'], fn (array $a, array $b): int => $b['total_ms'] <=> $a['total_ms']);

            foreach (array_slice($slot['statements'], $maxStatements, null, true) as $key => $dropped) {
                $slot['other']['count'] += $dropped['count'];
                $slot['other']['total_ms'] += $dropped['total_ms'];
                unset($slot['statements'][$key]);
            }
        }

        return $slot;
    }

    /** @return array{statements: array<string, array<string, mixed>>, other: array{count: int, total_ms: float}} */
    private static function emptySlot(): array
    {
        return ['statements' => [], 'other' => ['count' => 0, 'total_ms' => 0.0]];
    }

    private static function bucketFor(float $ms): int
    {
        foreach (self::BUCKETS as $index => $upper) {
            if ($ms <= $upper) {
                return $index;
            }
        }

        return count(self::BUCKETS);
    }

    /** @param  array<int, int>  $buckets */
    private static function p95(array $buckets, int $count, float $max): float
    {
        $needed = (int) ceil($count * 0.95);
        $seen = 0;
        ksort($buckets);

        foreach ($buckets as $bucket => $n) {
            $seen += $n;

            if ($seen >= $needed) {
                return round(min(self::BUCKETS[$bucket] ?? $max, $max), 1);
            }
        }

        return round($max, 1);
    }

    private function context(): string
    {
        if ($this->job !== null) {
            return 'job: '.$this->job->resolveName();
        }

        if ($this->command !== null && $this->command !== '') {
            return 'command: '.$this->command;
        }

        $app = Container::getInstance();

        if ($app->bound('request')) {
            $route = $app->make('request')->route();

            if (is_object($route) && method_exists($route, 'getName')) {
                $name = $route->getName();

                return 'route: '.(is_string($name) && $name !== '' ? $name : implode('|', $route->methods()).' /'.ltrim($route->uri(), '/'));
            }
        }

        return 'unknown';
    }

    private function driverOf(QueryExecuted $query): ?string
    {
        try {
            return $query->connection->getDriverName();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Registers one flush for the end of the current request or command
     * (once per application instance, so each Octane request gets its own).
     */
    private function flushAtTheEnd(): void
    {
        $app = Container::getInstance();

        if (isset($this->terminatingRegistered[$app]) || ! method_exists($app, 'terminating')) {
            return;
        }

        $this->terminatingRegistered[$app] = true;
        $app->terminating(fn () => $this->flush());
    }
}
