<?php

namespace Unified\SsoClient\Tests\Feature\Health;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Unified\SsoClient\Health\HealthChecks;
use Unified\SsoClient\Health\HealthReport;
use Unified\SsoClient\Health\SchedulerHeartbeat;
use Unified\SsoClient\Release\ScheduleGuard;
use Unified\SsoClient\Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    private const KEY = 'core-key';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.core_api_key', self::KEY);
        $app['config']->set('app.url', 'https://crew.example.com');
        $app['config']->set('sso.app_slug', 'testapp');
        $app['config']->set('sso.health.version', 'abc123');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
        $app['config']->set('sso.health.queues', ['default', 'imports']);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['filesystems.default' => 'local']);
        ScheduleGuard::flush();
    }

    private function health(): TestResponse
    {
        return $this->withToken(self::KEY)->getJson('/api/internal/health');
    }

    private function seedQueues(): void
    {
        $now = time();
        $job = ['payload' => '{"displayName":"App\\\\Jobs\\\\NotifyPatient","data":"Jane Doe 1970-01-01"}', 'attempts' => 0, 'created_at' => $now - 400];

        DB::table('jobs')->insert([
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now - 300] + $job,
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now - 10] + $job,
            ['queue' => 'default', 'reserved_at' => null, 'available_at' => $now + 600] + $job,
            ['queue' => 'default', 'reserved_at' => $now - 5, 'available_at' => $now - 20] + $job,
            ['queue' => 'imports', 'reserved_at' => null, 'available_at' => $now - 60] + $job,
        ]);

        foreach (['-2 hours', '-30 minutes', '-3 days'] as $i => $when) {
            DB::table('failed_jobs')->insert([
                'uuid' => "uuid-{$i}",
                'connection' => 'database',
                'queue' => 'default',
                'payload' => '{"data":"Jane Doe"}',
                'exception' => 'PDOException: patient Jane Doe at db-host.internal',
                'failed_at' => date('Y-m-d H:i:s', strtotime($when)),
            ]);
        }
    }

    public function test_it_is_refused_without_the_key(): void
    {
        $this->getJson('/api/internal/health')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/internal/health')->assertUnauthorized();
    }

    public function test_a_healthy_app_reports_every_vital_sign(): void
    {
        $this->seedQueues();
        SchedulerHeartbeat::beat();

        $response = $this->health()->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonPath('ok', true)
            ->assertJsonPath('app_slug', 'testapp')
            ->assertJsonPath('channel', 'stable')
            ->assertJsonPath('version', 'abc123')
            ->assertJsonPath('environment', 'testing')
            ->assertJsonPath('php', PHP_VERSION)
            ->assertJsonPath('laravel', $this->app->version())
            ->assertJsonPath('database.ok', true)
            ->assertJsonPath('cache.ok', true)
            ->assertJsonPath('cache.store', 'array')
            ->assertJsonPath('storage.ok', true)
            ->assertJsonPath('storage.disk', 'local')
            ->assertJsonPath('queues.ok', true)
            ->assertJsonPath('queues.driver', 'database')
            ->assertJsonPath('queues.queues.default.waiting', 2)
            ->assertJsonPath('queues.queues.default.delayed', 1)
            ->assertJsonPath('queues.queues.default.reserved', 1)
            ->assertJsonPath('queues.queues.default.capped', false)
            ->assertJsonPath('queues.queues.imports.waiting', 1)
            ->assertJsonPath('failed_jobs.ok', true)
            ->assertJsonPath('failed_jobs.last_24h', 2)
            ->assertJsonPath('failed_jobs.capped', false)
            ->assertJsonPath('scheduler.ok', true)
            ->assertJsonPath('scheduler.expected', true)
            ->assertJsonPath('scheduler.overdue', false)
            ->assertJsonPath('slow_queries.ok', true)
            ->assertJsonPath('slow_queries.total_count', 0);

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $response->json('time'));
        $this->assertEqualsWithDelta(300, $response->json('queues.queues.default.oldest_waiting_seconds'), 5);
        $this->assertIsFloat($response->json('database.query_ms') + 0.0);
        $this->assertSame(date('Y-m-d', strtotime('-30 minutes')), substr((string) $response->json('failed_jobs.newest_failed_at'), 0, 10));
        $this->assertLessThan(2000, $response->json('duration_ms'));
        Storage::disk('local')->assertDirectoryEmpty('.sso-health');
    }

    public function test_no_payload_exception_or_host_reaches_the_answer(): void
    {
        $this->seedQueues();

        $body = $this->health()->assertOk()->getContent();

        foreach (['Jane', 'Doe', 'NotifyPatient', 'PDOException', 'db-host', '1970'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_a_missing_heartbeat_is_overdue(): void
    {
        $this->health()
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('scheduler.ok', false)
            ->assertJsonPath('scheduler.overdue', true)
            ->assertJsonPath('scheduler.last_heartbeat_at', null);
    }

    public function test_an_old_heartbeat_is_overdue(): void
    {
        Cache::put(SchedulerHeartbeat::key(), time() - 600, 3600);

        $this->health()
            ->assertJsonPath('scheduler.overdue', true)
            ->assertJsonPath('scheduler.expected', true);
        $this->assertGreaterThanOrEqual(600, $this->health()->json('scheduler.seconds_since'));
    }

    public function test_beta_does_not_expect_a_heartbeat(): void
    {
        config(['sso.release.channel' => 'beta']);

        $this->health()
            ->assertJsonPath('channel', 'beta')
            ->assertJsonPath('scheduler.expected', false)
            ->assertJsonPath('scheduler.ok', null)
            ->assertJsonPath('scheduler.overdue', null);
    }

    public function test_a_failing_check_is_a_fixed_sentence_never_the_exception(): void
    {
        $this->app->bind(HealthChecks::class, fn () => new class extends HealthChecks
        {
            public function cache(): array
            {
                throw new RuntimeException('Connection refused [tcp://10.1.2.3:6379] password=hunter2');
            }
        });

        $response = $this->health()->assertOk();

        $response->assertJsonPath('ok', false)
            ->assertJsonPath('cache.ok', false)
            ->assertJsonPath('cache.error', HealthReport::ERRORS['cache'])
            ->assertJsonPath('database.ok', true);

        $this->assertStringNotContainsString('10.1.2.3', $response->getContent());
        $this->assertStringNotContainsString('hunter2', $response->getContent());
        $this->assertStringNotContainsString('RuntimeException', $response->getContent());
    }

    public function test_an_unreachable_database_fails_its_check_and_skips_the_ones_that_need_it(): void
    {
        config(['database.connections.testing.database' => '/nonexistent-dir/health.sqlite']);

        $this->health()
            ->assertOk()
            ->assertJsonPath('database.ok', false)
            ->assertJsonPath('database.error', HealthReport::ERRORS['database'])
            ->assertJsonPath('queues.error', HealthReport::DATABASE_DOWN)
            ->assertJsonPath('failed_jobs.error', HealthReport::DATABASE_DOWN)
            ->assertJsonPath('cache.ok', true);
    }

    public function test_a_slow_check_times_out(): void
    {
        config(['sso.health.check_timeout_ms' => 5]);

        $this->app->bind(HealthChecks::class, fn () => new class extends HealthChecks
        {
            public function cache(): array
            {
                usleep(30_000);

                return parent::cache();
            }
        });

        $this->health()
            ->assertOk()
            ->assertJsonPath('cache.ok', false)
            ->assertJsonPath('cache.error', HealthReport::TIMED_OUT);
    }

    public function test_checks_after_the_budget_are_not_run(): void
    {
        config(['sso.health.budget_ms' => 20, 'sso.health.check_timeout_ms' => 1000]);

        $this->app->bind(HealthChecks::class, fn () => new class extends HealthChecks
        {
            public bool $storageRan = false;

            public function database(): array
            {
                usleep(40_000);

                return parent::database();
            }
        });

        $response = $this->health()->assertOk();

        $response->assertJsonPath('database.ok', true);

        foreach (['cache', 'queues', 'failed_jobs', 'scheduler', 'slow_queries', 'storage'] as $check) {
            $response->assertJsonPath("{$check}.ok", false)->assertJsonPath("{$check}.error", HealthReport::OUT_OF_BUDGET);
        }
    }

    public function test_the_storage_check_can_be_switched_off(): void
    {
        config(['sso.health.storage' => false]);

        $this->health()->assertJsonPath('storage', null);
    }

    public function test_a_failing_disk_is_reported(): void
    {
        config(['filesystems.disks.broken' => ['driver' => 'nope'], 'filesystems.default' => 'broken']);

        $this->health()
            ->assertJsonPath('storage.ok', false)
            ->assertJsonPath('storage.error', HealthReport::ERRORS['storage']);
    }

    public function test_drivers_that_cannot_tell_answer_null_not_an_error(): void
    {
        config([
            'queue.default' => 'sqs',
            'queue.connections.sqs' => ['driver' => 'sqs', 'queue' => 'default'],
            'queue.failed.driver' => 'dynamodb',
        ]);

        $this->health()
            ->assertJsonPath('queues.ok', true)
            ->assertJsonPath('queues.driver', 'sqs')
            ->assertJsonPath('queues.queues.default.waiting', null)
            ->assertJsonPath('queues.queues.default.oldest_waiting_seconds', null)
            ->assertJsonPath('failed_jobs', null);
    }

    public function test_a_missing_failed_jobs_table_answers_null(): void
    {
        Schema::drop('failed_jobs');

        $this->health()->assertJsonPath('failed_jobs', null);
    }

    public function test_the_version_falls_back_to_the_sentry_release(): void
    {
        config(['sso.health.version' => null, 'sentry.release' => 'def456']);

        $this->health()->assertJsonPath('version', 'def456');
    }

    public function test_it_never_answers_500_even_when_the_report_cannot_be_built(): void
    {
        $this->app->bind(HealthReport::class, fn () => throw new RuntimeException('secret detail'));

        $response = $this->health()->assertOk();

        $response->assertJsonPath('ok', false)->assertJsonPath('error', 'The health report could not be built.');
        $this->assertStringNotContainsString('secret detail', $response->getContent());
    }
}
