<?php

namespace Unified\SsoClient\Tests\Feature\Security;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\Security\Jobs\FlushSecurityEventSummary;
use Unified\SsoClient\Security\Jobs\SendSecurityEventToUnified;
use Unified\SsoClient\Security\SecurityEventCoalescer;
use Unified\SsoClient\Security\SecurityEvents;
use Unified\SsoClient\Tests\TestCase;

class SecurityEventGroupingTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('security.enabled', true);
        $app['config']->set('sso.base_url', 'https://sso.test');
        $app['config']->set('sso.app_slug', 'public-website');
        $app['config']->set('security.token', 'core-api-key');

        $app['config']->set('cache.default', 'database');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('security.coalesce.window_seconds', 300);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Start of a window, so a burst stays inside one.
        Carbon::setTestNow(Carbon::createFromTimestamp(intdiv(time(), 300) * 300 + 10));
        Queue::fake();
        Http::fake(['https://sso.test/*' => Http::response(['ok' => true], 201)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_burst_of_identical_warnings_sends_one_report_now_and_one_summary(): void
    {
        $firstAt = Carbon::now()->toIso8601String();

        foreach (range(1, 30) as $i) {
            $this->signatureFailed($i % 3 === 0 ? 'company.updated' : 'user.updated');
            Carbon::setTestNow(Carbon::now()->addSeconds(5));
        }

        Queue::assertPushed(SendSecurityEventToUnified::class, 1);
        Queue::assertPushed(SendSecurityEventToUnified::class, fn (SendSecurityEventToUnified $job): bool => $job->payload['occurred_at'] === $firstAt
            && ! isset($job->payload['count']));
        Queue::assertPushed(FlushSecurityEventSummary::class, 1);

        $flush = Queue::pushed(FlushSecurityEventSummary::class)->first();
        $this->assertNotNull($flush->delay);

        $this->runFlush($flush, Carbon::createFromTimestamp(($flush->bucket + 1) * 300 + 6));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $data['event'] === 'webhook.signature_failed'
                && $data['severity'] === 'warning'
                && $data['count'] === 29
                && $data['first_occurred_at'] !== null
                && $data['last_occurred_at'] === $data['occurred_at']
                && $data['first_occurred_at'] < $data['last_occurred_at']
                && $data['context']['signature_present'] === true
                && ! array_key_exists('sso_event', $data['context'])
                && $data['context']['sso_event_counts'] === ['user.updated' => 19, 'company.updated' => 10];
        });
    }

    public function test_the_summary_is_sent_once_even_if_flushed_twice(): void
    {
        foreach (range(1, 5) as $i) {
            $this->signatureFailed();
        }

        $flush = Queue::pushed(FlushSecurityEventSummary::class)->first();
        $after = Carbon::createFromTimestamp(($flush->bucket + 1) * 300 + 6);

        $this->runFlush($flush, $after);
        $this->runFlush($flush, $after);

        Http::assertSentCount(1);
    }

    public function test_a_summary_job_run_before_the_window_ends_sends_nothing(): void
    {
        foreach (range(1, 5) as $i) {
            $this->signatureFailed();
        }

        $flush = Queue::pushed(FlushSecurityEventSummary::class)->first();
        $this->runFlush($flush, Carbon::now());

        Http::assertNothingSent();

        $this->runFlush($flush, Carbon::createFromTimestamp(($flush->bucket + 1) * 300 + 6));

        Http::assertSent(fn (Request $request): bool => $request->data()['count'] === 4);
    }

    public function test_the_next_repeat_after_the_window_sends_the_summary_when_the_job_never_ran(): void
    {
        foreach (range(1, 8) as $i) {
            $this->signatureFailed();
        }

        Carbon::setTestNow(Carbon::now()->addSeconds(300));
        $this->signatureFailed();

        $sent = Queue::pushed(SendSecurityEventToUnified::class);
        $this->assertCount(3, $sent);
        $this->assertSame(7, $sent->firstWhere(fn ($job) => isset($job->payload['count']))?->payload['count']);
        $this->assertCount(2, $sent->filter(fn ($job) => ! isset($job->payload['count'])));

        // The queued job finds the window already sent.
        $flush = Queue::pushed(FlushSecurityEventSummary::class)->first();
        $this->runFlush($flush, Carbon::now()->addSeconds(10));
        Http::assertNothingSent();
    }

    public function test_one_event_alone_sends_no_summary(): void
    {
        $this->signatureFailed();

        Queue::assertPushed(SendSecurityEventToUnified::class, 1);
        Queue::assertNotPushed(FlushSecurityEventSummary::class);
    }

    public function test_critical_events_are_never_grouped(): void
    {
        foreach (range(1, 5) as $i) {
            app(SecurityEvents::class)->critical('honeytoken.api_key_used', ['ip' => '203.0.113.7', 'route' => 'api.internal']);
            app(SecurityEvents::class)->warning('auth.canary_login_attempt', ['ip' => '203.0.113.7', 'route' => 'login', 'email' => 'canary@x.test']);
        }

        Queue::assertPushed(SendSecurityEventToUnified::class, 10);
        Queue::assertNotPushed(FlushSecurityEventSummary::class);
    }

    public function test_events_listed_as_never_grouped_go_one_by_one(): void
    {
        config(['security.coalesce.never' => ['phi.export']]);

        foreach (range(1, 4) as $i) {
            app(SecurityEvents::class)->warning('phi.export', ['ip' => '203.0.113.7', 'route' => 'export', 'records' => 10]);
        }

        Queue::assertPushed(SendSecurityEventToUnified::class, 4);
    }

    public function test_different_addresses_users_and_causes_are_not_merged(): void
    {
        $security = app(SecurityEvents::class);

        foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3'] as $ip) {
            $security->warning('auth.failed_login', ['ip' => $ip, 'route' => 'login', 'email' => 'a@agency.test']);
        }
        foreach (['b@agency.test', 'c@agency.test'] as $email) {
            $security->warning('auth.failed_login', ['ip' => '198.51.100.1', 'route' => 'login', 'email' => $email]);
        }
        foreach ([11, 12] as $ssoUserId) {
            $security->warning('assistant.tool_denied', ['ip' => '198.51.100.1', 'route' => 'assistant', 'sso_user_id' => $ssoUserId]);
        }
        $this->signatureFailed(signaturePresent: true);
        $this->signatureFailed(signaturePresent: false);

        Queue::assertPushed(SendSecurityEventToUnified::class, 9);
        Queue::assertNotPushed(FlushSecurityEventSummary::class);

        $security->warning('auth.failed_login', ['ip' => '198.51.100.1', 'route' => 'login', 'email' => 'a@agency.test']);
        Queue::assertPushed(SendSecurityEventToUnified::class, 9);
        Queue::assertPushed(FlushSecurityEventSummary::class, 1);
    }

    public function test_the_per_delivery_map_is_capped(): void
    {
        foreach (range(1, 16) as $i) {
            $this->signatureFailed("event.{$i}");
        }

        $flush = Queue::pushed(FlushSecurityEventSummary::class)->first();
        $this->runFlush($flush, Carbon::createFromTimestamp(($flush->bucket + 1) * 300 + 6));

        Http::assertSent(function (Request $request): bool {
            $counts = $request->data()['context']['sso_event_counts'];

            return $request->data()['count'] === 15
                && count($counts) === 11
                && $counts['(other)'] === 5
                && array_sum($counts) === 15;
        });
    }

    public function test_a_cache_failure_falls_back_to_individual_sends(): void
    {
        config([
            'cache.stores.broken' => ['driver' => 'database', 'connection' => 'missing', 'table' => 'cache'],
            'security.coalesce.store' => 'broken',
        ]);

        foreach (range(1, 5) as $i) {
            $this->signatureFailed();
        }

        Queue::assertPushed(SendSecurityEventToUnified::class, 5);
        Queue::assertNotPushed(FlushSecurityEventSummary::class);
    }

    public function test_a_per_instance_cache_or_sync_queue_sends_individually(): void
    {
        config(['cache.default' => 'array']);
        foreach (range(1, 3) as $i) {
            $this->signatureFailed();
        }
        Queue::assertPushed(SendSecurityEventToUnified::class, 3);

        config(['cache.default' => 'database', 'queue.default' => 'sync']);
        foreach (range(1, 3) as $i) {
            $this->signatureFailed();
        }
        Queue::assertPushed(SendSecurityEventToUnified::class, 6);
        Queue::assertNotPushed(FlushSecurityEventSummary::class);
    }

    public function test_grouping_can_be_switched_off(): void
    {
        config(['security.coalesce.enabled' => false]);

        foreach (range(1, 3) as $i) {
            $this->signatureFailed();
        }

        Queue::assertPushed(SendSecurityEventToUnified::class, 3);
    }

    private function signatureFailed(string $ssoEvent = 'user.updated', bool $signaturePresent = true): void
    {
        app(SecurityEvents::class)->warning('webhook.signature_failed', [
            'ip' => '203.0.113.7',
            'route' => 'sso.provision',
            'sso_event' => $ssoEvent,
            'signature_present' => $signaturePresent,
        ]);
    }

    private function runFlush(FlushSecurityEventSummary $job, Carbon $at): void
    {
        $previous = Carbon::now();
        Carbon::setTestNow($at);

        $job->handle(app(SecurityEventCoalescer::class));

        Carbon::setTestNow($previous);
    }
}
