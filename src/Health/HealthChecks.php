<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;

/**
 * The individual vital signs. Each returns the fields it adds to its block
 * (HealthReport adds `ok` and `latency_ms`), null for "this driver cannot
 * tell", or throws; HealthReport turns any throw into a fixed sentence.
 * Bound in the container so a test (or an app with an unusual setup) can
 * replace one check.
 */
class HealthChecks
{
    /** Counts on a database queue stop here; `capped` says the real number is higher. */
    public const QUEUE_COUNT_CAP = 10000;

    /** Failed jobs read newest-first by primary key, never more than this. */
    public const FAILED_JOBS_CAP = 1000;

    private const PROBE_CONNECTION = 'sso_health_probe';

    /**
     * `select 1` on a fresh copy of the default connection with a one
     * second connect timeout, so an unreachable server fails this check
     * instead of the whole request.
     *
     * @return array<string, mixed>
     */
    public function database(): array
    {
        $default = (string) config('database.default');
        $settings = config("database.connections.{$default}");

        if (! is_array($settings)) {
            throw new RuntimeException('No default connection.');
        }

        $settings['options'] = array_replace((array) ($settings['options'] ?? []), [PDO::ATTR_TIMEOUT => 1]);
        config(['database.connections.'.self::PROBE_CONNECTION => $settings]);

        try {
            $connection = DB::connection(self::PROBE_CONNECTION);

            $started = hrtime(true);
            $connection->getPdo();
            $connectMs = self::since($started);

            $started = hrtime(true);
            $connection->select('select 1');

            return ['connect_ms' => $connectMs, 'query_ms' => self::since($started)];
        } finally {
            DB::purge(self::PROBE_CONNECTION);
            config(['database.connections.'.self::PROBE_CONNECTION => null]);
        }
    }

    /** @return array<string, mixed> */
    public function cache(): array
    {
        $key = 'sso:health:probe:'.Str::random(16);
        $value = Str::random(8);
        $cache = Cache::store();

        $cache->put($key, $value, 60);
        $read = $cache->get($key);
        $cache->forget($key);

        if ($read !== $value) {
            throw new RuntimeException('Read back a different value.');
        }

        return ['store' => (string) config('cache.default')];
    }

    /** @return array<string, mixed>|null */
    public function storage(): ?array
    {
        if (! config('sso.health.storage', true)) {
            return null;
        }

        $disk = Storage::disk();
        $path = '.sso-health/'.Str::random(16).'.txt';
        $value = Str::random(8);

        $disk->put($path, $value);

        try {
            if ($disk->get($path) !== $value) {
                throw new RuntimeException('Read back a different value.');
            }
        } finally {
            $disk->delete($path);
        }

        return ['disk' => (string) config('filesystems.default')];
    }

    /** @return array<string, mixed> */
    public function queues(): array
    {
        $connection = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$connection}.driver");
        $queues = [];

        foreach ($this->queueNames() as $name) {
            $queues[$name] = match ($driver) {
                'database' => $this->databaseQueue($connection, $name),
                'redis' => $this->redisQueue($connection, $name),
                default => self::unknownQueue(),
            };
        }

        return ['connection' => $connection, 'driver' => $driver, 'queues' => $queues];
    }

    /** @return array<string, mixed>|null */
    public function failedJobs(): ?array
    {
        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return null;
        }

        $connection = config('queue.failed.database');
        $table = (string) config('queue.failed.table', 'failed_jobs');

        if (! Schema::connection($connection)->hasTable($table)) {
            return null;
        }

        $times = DB::connection($connection)->table($table)
            ->orderByDesc('id')
            ->limit(self::FAILED_JOBS_CAP + 1)
            ->pluck('failed_at')
            ->map(fn (mixed $at): ?int => $at === null ? null : (strtotime((string) $at) ?: null));

        $cutoff = time() - 86400;
        $inWindow = $times->filter(fn (?int $at): bool => $at !== null && $at >= $cutoff)->count();
        $newest = $times->filter()->max();

        return [
            'last_24h' => min($inWindow, self::FAILED_JOBS_CAP),
            'capped' => $inWindow > self::FAILED_JOBS_CAP,
            'newest_failed_at' => $newest === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $newest),
        ];
    }

    /** @return array<string, mixed> */
    public function scheduler(): array
    {
        return SchedulerHeartbeat::status();
    }

    /** @return array<string, mixed>|null */
    public function slowQueries(): ?array
    {
        if (! config('sso.health.slow_queries', true)) {
            return null;
        }

        return SlowQueryRecorder::report();
    }

    /** @return list<string> */
    protected function queueNames(): array
    {
        $names = array_values(array_filter(
            array_map(fn (mixed $name): string => trim((string) $name), (array) config('sso.health.queues', ['default'])),
            fn (string $name): bool => $name !== '',
        ));

        return $names === [] ? ['default'] : array_values(array_unique($names));
    }

    /** @return array<string, mixed> */
    protected function databaseQueue(string $connection, string $queue): array
    {
        $settings = (array) config("queue.connections.{$connection}");
        $db = DB::connection($settings['connection'] ?? null);
        $table = (string) ($settings['table'] ?? 'jobs');
        $now = time();
        $jobs = fn (): Builder => $db->table($table)->where('queue', $queue);

        $waiting = $this->cappedCount($jobs()->whereNull('reserved_at')->where('available_at', '<=', $now));
        $delayed = $this->cappedCount($jobs()->whereNull('reserved_at')->where('available_at', '>', $now));
        $reserved = $this->cappedCount($jobs()->whereNotNull('reserved_at'));

        $oldest = $jobs()->whereNull('reserved_at')->where('available_at', '<=', $now)->orderBy('id')->value('available_at');

        return [
            'waiting' => min($waiting, self::QUEUE_COUNT_CAP),
            'delayed' => min($delayed, self::QUEUE_COUNT_CAP),
            'reserved' => min($reserved, self::QUEUE_COUNT_CAP),
            'oldest_waiting_seconds' => is_numeric($oldest) ? max(0, $now - (int) $oldest) : null,
            'capped' => max($waiting, $delayed, $reserved) > self::QUEUE_COUNT_CAP,
        ];
    }

    /**
     * Redis answers sizes in O(1) (LLEN / ZCARD). Laravel 12+ exposes them on
     * the queue; on Laravel 11 they are read from the same keys. The oldest
     * job's age needs Laravel 12+'s `createdAt` in the payload.
     *
     * @return array<string, mixed>
     */
    protected function redisQueue(string $connection, string $queue): array
    {
        $redis = Queue::connection($connection);

        if (method_exists($redis, 'pendingSize')) {
            $created = $redis->creationTimeOfOldestPendingJob($queue);

            return [
                'waiting' => (int) $redis->pendingSize($queue),
                'delayed' => (int) $redis->delayedSize($queue),
                'reserved' => (int) $redis->reservedSize($queue),
                'oldest_waiting_seconds' => is_numeric($created) ? max(0, time() - (int) $created) : null,
                'capped' => false,
            ];
        }

        $client = $redis->getConnection();
        $key = $redis->getQueue($queue);

        return [
            'waiting' => (int) $client->llen($key),
            'delayed' => (int) $client->zcard($key.':delayed'),
            'reserved' => (int) $client->zcard($key.':reserved'),
            'oldest_waiting_seconds' => null,
            'capped' => false,
        ];
    }

    /** @return array<string, null> */
    protected static function unknownQueue(): array
    {
        return ['waiting' => null, 'delayed' => null, 'reserved' => null, 'oldest_waiting_seconds' => null, 'capped' => null];
    }

    /** A count that reads at most CAP + 1 index entries. */
    protected function cappedCount(Builder $query): int
    {
        return $query->getConnection()->query()
            ->fromSub($query->select('id')->limit(self::QUEUE_COUNT_CAP + 1), 'capped_jobs')
            ->count();
    }

    public static function since(int $hrtime): float
    {
        return round((hrtime(true) - $hrtime) / 1e6, 2);
    }
}
