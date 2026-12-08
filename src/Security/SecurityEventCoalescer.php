<?php

declare(strict_types=1);

namespace Unified\SsoClient\Security;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;
use Unified\SsoClient\Security\Jobs\FlushSecurityEventSummary;

/**
 * Groups repeats of the same security event so one cause sends a handful
 * of reports, not thousands (a signing mismatch once sent 13,722 separate
 * webhook.signature_failed reports from the public website).
 *
 * Time is cut into fixed windows (security.coalesce.window_seconds). The
 * first occurrence of an event in a window is sent at once, exactly as
 * before, so nothing is detected later. Every further identical occurrence
 * in that window only bumps a counter in the shared cache. After the
 * window ends one summary report carries the count, first_occurred_at and
 * last_occurred_at; SSO's velocity rules weigh it by that count.
 *
 * The summary is sent by whichever comes first:
 *  - a FlushSecurityEventSummary job queued with a delay to the end of the
 *    window when the first repeat is counted (no scheduler needed), or
 *  - the next occurrence of the same event in a later window.
 * Both claim the window with Cache::add, so it is sent once.
 *
 * Fails open: an event that cannot be counted (cache error, a cache or
 * queue that is not shared between instances, a sync queue that cannot
 * delay the summary) is sent on its own, as before.
 */
class SecurityEventCoalescer
{
    /** Cache drivers shared by every instance and worker of an app. */
    private const SHARED_CACHE_DRIVERS = ['database', 'redis', 'memcached', 'dynamodb'];

    /** Always sent one by one: guaranteed true positives. */
    private const MUST_SEND = ['honeytoken.api_key_used', 'auth.canary_login_attempt'];

    /**
     * Context keys that describe a single occurrence rather than the cause.
     * They are left out of the "same event" comparison and summarised as a
     * counted map ("{key}_counts") on the summary. Every other context key
     * must match for two occurrences to be grouped.
     */
    private const SUMMARISED_CONTEXT = [
        'webhook.signature_failed' => ['sso_event'],
    ];

    /** Distinct values kept per summarised key; the rest count as "(other)". */
    private const SUMMARY_VALUE_CAP = 10;

    /** Seconds after a window ends before it is summarised (clock drift between instances). */
    public const GRACE_SECONDS = 5;

    private const KEY_PREFIX = 'sso-client:security-events:';

    /**
     * Whether this occurrence must be sent now. False means it was counted
     * into the current window's summary. Never throws.
     *
     * @param  array<string, mixed>  $payload
     * @return array{send: bool, due: list<array<string, mixed>>}
     */
    public function admit(array $payload): array
    {
        if (! $this->groupable($payload)) {
            return ['send' => true, 'due' => []];
        }

        try {
            $cache = $this->cache();
            $fingerprint = $this->fingerprint($payload);
            $now = Carbon::now();
            $window = $this->windowSeconds();
            $bucket = intdiv($now->getTimestamp(), $window);
            $ttl = $this->ttl();

            $due = [];
            $pending = $cache->get($this->pendingKey($fingerprint));
            if (is_int($pending) && $pending < $bucket) {
                $summary = $this->flush($fingerprint, $pending);
                if ($summary !== null) {
                    $due[] = $summary;
                }
            }

            if ($cache->add($this->key($fingerprint, $bucket, 'first'), 1, $ttl)) {
                return ['send' => true, 'due' => $due];
            }

            $occurredAt = (string) ($payload['occurred_at'] ?? $now->toIso8601String());
            $countKey = $this->key($fingerprint, $bucket, 'count');

            $cache->add($this->key($fingerprint, $bucket, 'payload'), $this->template($payload), $ttl);
            $cache->add($this->key($fingerprint, $bucket, 'first_at'), $occurredAt, $ttl);
            $cache->put($this->key($fingerprint, $bucket, 'last_at'), $occurredAt, $ttl);
            $cache->put($this->pendingKey($fingerprint), $bucket, $ttl);
            $this->tallySummarised($cache, $fingerprint, $bucket, $payload, $ttl);

            if ($cache->add($countKey, 0, $ttl)) {
                $this->queueFlush($fingerprint, $bucket);
            }

            // Last, so a failure anywhere above sends the event on its own
            // instead of counting it as well.
            if ($cache->increment($countKey) === false) {
                return ['send' => true, 'due' => $due];
            }

            return ['send' => false, 'due' => $due];
        } catch (Throwable) {
            return ['send' => true, 'due' => $due ?? []];
        }
    }

    /**
     * The summary report for one window, once that window has ended, or
     * null when it has not ended, nothing was counted or another process
     * already sent it. Never throws.
     *
     * @return array<string, mixed>|null
     */
    public function flush(string $fingerprint, int $bucket): ?array
    {
        try {
            $windowEnd = ($bucket + 1) * $this->windowSeconds();
            if (Carbon::now()->getTimestamp() < $windowEnd + self::GRACE_SECONDS) {
                return null;
            }

            $cache = $this->cache();

            if (! $cache->add($this->key($fingerprint, $bucket, 'flushed'), 1, $this->ttl())) {
                return null;
            }

            $count = (int) $cache->get($this->key($fingerprint, $bucket, 'count'), 0);
            $template = $cache->get($this->key($fingerprint, $bucket, 'payload'));

            if ($count < 1 || ! is_array($template)) {
                return null;
            }

            $firstAt = $cache->get($this->key($fingerprint, $bucket, 'first_at'));
            $lastAt = $cache->get($this->key($fingerprint, $bucket, 'last_at')) ?? $firstAt;

            $context = is_array($template['context'] ?? null) ? $template['context'] : [];
            foreach ($this->summarisedKeys((string) ($template['event'] ?? '')) as $key) {
                $tally = $this->readTally($cache, $fingerprint, $bucket, $key);
                if ($tally !== []) {
                    $context[$key.'_counts'] = $tally;
                }
            }

            if ($cache->get($this->pendingKey($fingerprint)) === $bucket) {
                $cache->forget($this->pendingKey($fingerprint));
            }

            return array_merge($template, [
                'context' => $context === [] ? null : $context,
                'count' => $count,
                'first_occurred_at' => $firstAt,
                'last_occurred_at' => $lastAt,
                'occurred_at' => $lastAt,
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function fingerprint(array $payload): string
    {
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        foreach ($this->summarisedKeys((string) $payload['event']) as $key) {
            unset($context[$key]);
        }
        ksort($context);

        return sha1((string) json_encode([
            $payload['app_key'] ?? null,
            $payload['event'] ?? null,
            $payload['severity'] ?? null,
            $payload['route'] ?? null,
            $payload['ip'] ?? null,
            $payload['sso_company_id'] ?? null,
            $payload['sso_user_id'] ?? null,
            $context,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function groupable(array $payload): bool
    {
        if (! (bool) config('security.coalesce.enabled', true)) {
            return false;
        }

        $event = (string) ($payload['event'] ?? '');

        if (($payload['severity'] ?? null) === SecurityEvents::SEVERITY_CRITICAL
            || in_array($event, self::MUST_SEND, true)
            || in_array($event, (array) config('security.coalesce.never', []), true)) {
            return false;
        }

        try {
            return $this->sharedCache() && $this->delayableQueue();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A per-instance cache (array, file) would group only what one
     * instance sees and could strand a count where the queued summary
     * job never looks.
     */
    protected function sharedCache(): bool
    {
        $store = $this->storeName();
        $driver = config("cache.stores.{$store}.driver");

        return in_array($driver, self::SHARED_CACHE_DRIVERS, true);
    }

    /**
     * A sync queue runs the summary job at once, before its window ends,
     * so it could only ever be sent by a later repeat.
     */
    protected function delayableQueue(): bool
    {
        $connection = $this->queueConnection();
        $driver = config("queue.connections.{$connection}.driver");

        return is_string($driver) && $driver !== '' && $driver !== 'sync' && $driver !== 'null';
    }

    protected function queueFlush(string $fingerprint, int $bucket): void
    {
        try {
            $job = (new FlushSecurityEventSummary($fingerprint, $bucket))
                ->delay(Carbon::createFromTimestamp(($bucket + 1) * $this->windowSeconds() + self::GRACE_SECONDS + 1));

            $job->onConnection($this->queueConnection());

            $queue = config('security.queue');
            if (is_string($queue) && $queue !== '') {
                $job->onQueue($queue);
            }

            dispatch($job);
        } catch (Throwable) {
            // The next repeat in a later window sends the summary instead.
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function template(array $payload): array
    {
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        foreach ($this->summarisedKeys((string) $payload['event']) as $key) {
            unset($context[$key]);
        }

        $payload['context'] = $context === [] ? null : $context;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function tallySummarised(Repository $cache, string $fingerprint, int $bucket, array $payload, int $ttl): void
    {
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];

        foreach ($this->summarisedKeys((string) $payload['event']) as $key) {
            $value = $this->summaryValue($context[$key] ?? null);
            $valuesKey = $this->key($fingerprint, $bucket, "values:{$key}");
            $values = $cache->get($valuesKey, []);
            $values = is_array($values) ? $values : [];

            if (! in_array($value, $values, true)) {
                if (count($values) >= self::SUMMARY_VALUE_CAP) {
                    $value = '(other)';
                }
                if (! in_array($value, $values, true)) {
                    $values[] = $value;
                    $cache->put($valuesKey, $values, $ttl);
                }
            }

            $tallyKey = $this->key($fingerprint, $bucket, "tally:{$key}:".sha1($value));
            $cache->add($tallyKey, 0, $ttl);
            $cache->increment($tallyKey);
        }
    }

    /**
     * @return array<string, int>
     */
    protected function readTally(Repository $cache, string $fingerprint, int $bucket, string $key): array
    {
        $values = $cache->get($this->key($fingerprint, $bucket, "values:{$key}"), []);
        $tally = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $count = (int) $cache->get($this->key($fingerprint, $bucket, "tally:{$key}:".sha1((string) $value)), 0);
            if ($count > 0) {
                $tally[(string) $value] = $count;
            }
        }

        arsort($tally);

        return $tally;
    }

    protected function summaryValue(mixed $value): string
    {
        return match (true) {
            $value === null, $value === '' => '(none)',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => mb_substr((string) $value, 0, 64),
            default => '(other)',
        };
    }

    /**
     * @return list<string>
     */
    protected function summarisedKeys(string $event): array
    {
        return self::SUMMARISED_CONTEXT[$event] ?? [];
    }

    protected function key(string $fingerprint, int $bucket, string $part): string
    {
        return self::KEY_PREFIX."{$fingerprint}:{$bucket}:{$part}";
    }

    protected function pendingKey(string $fingerprint): string
    {
        return self::KEY_PREFIX."{$fingerprint}:pending";
    }

    protected function cache(): Repository
    {
        return Cache::store($this->storeName());
    }

    protected function storeName(): string
    {
        $store = config('security.coalesce.store');

        return is_string($store) && $store !== '' ? $store : (string) config('cache.default');
    }

    protected function queueConnection(): string
    {
        $connection = config('security.queue_connection');

        return is_string($connection) && $connection !== '' ? $connection : (string) config('queue.default');
    }

    public function windowSeconds(): int
    {
        return max(10, (int) config('security.coalesce.window_seconds', 300));
    }

    /** Long enough to outlive a late or retried summary job. */
    protected function ttl(): int
    {
        return $this->windowSeconds() + 86400;
    }
}
