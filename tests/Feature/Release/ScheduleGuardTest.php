<?php

namespace Unified\SsoClient\Tests\Feature\Release;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Unified\SsoClient\Health\SchedulerHeartbeat;
use Unified\SsoClient\Release\ChannelGuardedSchedule;
use Unified\SsoClient\Release\ScheduleGuard;
use Unified\SsoClient\Security\Jobs\SendSecurityEventToUnified;
use Unified\SsoClient\Tests\TestCase;

class ScheduleGuardTest extends TestCase
{
    public static int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$runs = 0;
        ScheduleGuard::flush();
    }

    protected function tearDown(): void
    {
        ScheduleGuard::flush();

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://crew.example.com');
        $app['config']->set('security.enabled', true);
        $app['config']->set('sso.base_url', 'https://sso.example.test');
        $app['config']->set('sso.app_slug', 'testapp');
        $app['config']->set('security.token', 'core-api-key');
    }

    private function freshSchedule(): Schedule
    {
        $this->app->forgetInstance(Schedule::class);

        $schedule = $this->app->make(Schedule::class);
        $schedule->call(fn () => self::$runs++)->everyMinute()->name('guard-test-entry');

        return $schedule;
    }

    public function test_the_container_hands_out_one_guarded_schedule(): void
    {
        $schedule = $this->freshSchedule();

        $this->assertInstanceOf(ChannelGuardedSchedule::class, $schedule);
        $this->assertSame($schedule, $this->app->make(Schedule::class));
    }

    public function test_stable_runs_due_events(): void
    {
        config(['sso.release.channel' => 'stable']);

        $due = $this->freshSchedule()->dueEvents($this->app)->map(fn (Event $event): ?string => $event->description)->all();

        $this->assertContains('guard-test-entry', $due);

        Artisan::call('schedule:run');

        $this->assertSame(1, self::$runs);
    }

    public function test_beta_runs_nothing(): void
    {
        config(['sso.release.channel' => 'beta']);

        $this->assertCount(0, $this->freshSchedule()->dueEvents($this->app));

        Artisan::call('schedule:run');

        $this->assertSame(0, self::$runs);
        $this->assertStringContainsString('No scheduled commands are ready to run', Artisan::output());
    }

    public function test_alpha_runs_nothing(): void
    {
        config(['sso.release.channel' => 'alpha']);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertSame(0, self::$runs);
    }

    public function test_an_app_can_widen_the_list(): void
    {
        config([
            'sso.release.channel' => 'alpha',
            'sso.release.schedule_channels' => ['stable', 'alpha'],
        ]);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertSame(1, self::$runs);
    }

    public function test_a_list_without_stable_stops_stable_too(): void
    {
        config(['sso.release.schedule_channels' => ['alpha']]);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertSame(0, self::$runs);
    }

    public function test_schedule_list_still_lists_on_beta(): void
    {
        config(['sso.release.channel' => 'beta']);

        $schedule = $this->freshSchedule();

        $this->assertContains('guard-test-entry', array_map(fn (Event $event): ?string => $event->description, $schedule->events()));

        Artisan::call('schedule:list');

        $this->assertStringContainsString('guard-test-entry', Artisan::output());
    }

    public function test_the_health_heartbeat_is_scheduled_only_where_scheduling_is_allowed(): void
    {
        $names = fn (): array => array_map(fn (Event $event): ?string => $event->description, $this->freshSchedule()->events());

        $this->assertContains(SchedulerHeartbeat::EVENT_NAME, $names());

        config(['sso.release.channel' => 'beta']);
        $this->assertNotContains(SchedulerHeartbeat::EVENT_NAME, $names());

        config(['sso.release.channel' => 'stable', 'sso.health.scheduler_heartbeat' => false]);
        $this->assertNotContains(SchedulerHeartbeat::EVENT_NAME, $names());
    }

    public function test_the_heartbeat_writes_when_the_schedule_runs(): void
    {
        config(['cache.default' => 'array']);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertEqualsWithDelta(time(), Cache::get(SchedulerHeartbeat::key()), 5);
    }

    public function test_an_unset_channel_on_a_normal_host_runs(): void
    {
        config(['sso.release.channel' => null]);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertSame(1, self::$runs);
    }

    public function test_production_hosts_never_trip_the_backstop(): void
    {
        config(['sso.release.channel' => null]);

        foreach ([
            'https://crew.example.com',
            'https://beta.example.com',
            'https://alphabet-app.example.com',
            'https://app-betamax.example.com',
            'https://app.example-beta-tools.com/beta-',
            'http://localhost',
            '',
        ] as $url) {
            config(['app.url' => $url]);

            $this->assertNull(ScheduleGuard::mismatchedHostMarker(), $url);
            $this->assertTrue(ScheduleGuard::allowsSchedule(), $url);
        }
    }

    public function test_an_unset_channel_on_a_beta_host_runs_nothing_and_reports_once(): void
    {
        Queue::fake();
        Log::spy();

        config(['sso.release.channel' => null, 'app.url' => 'https://crew-beta.example.com']);

        $this->freshSchedule();
        Artisan::call('schedule:run');
        Artisan::call('schedule:run');

        $this->assertSame(0, self::$runs);

        Queue::assertPushed(SendSecurityEventToUnified::class, 1);
        Queue::assertPushed(SendSecurityEventToUnified::class, fn (SendSecurityEventToUnified $job): bool => $job->payload['event'] === ScheduleGuard::MISMATCH_EVENT
            && $job->payload['severity'] === 'warning'
            && $job->payload['context'] === ['channel' => 'stable', 'host_marker' => '-beta.']);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'channel marker'))
            ->once();
    }

    public function test_an_explicit_stable_on_an_alpha_host_is_also_stopped(): void
    {
        config(['sso.release.channel' => 'stable', 'app.url' => 'https://crew-alpha.example.com']);

        $this->freshSchedule();
        Artisan::call('schedule:run');

        $this->assertSame(0, self::$runs);
        $this->assertSame('-alpha.', ScheduleGuard::mismatchedHostMarker());
    }

    public function test_a_beta_channel_on_a_beta_host_is_not_a_mismatch(): void
    {
        Queue::fake();

        config(['sso.release.channel' => 'beta', 'app.url' => 'https://crew-beta.example.com']);

        $this->assertNull(ScheduleGuard::mismatchedHostMarker());
        $this->assertFalse(ScheduleGuard::allowsSchedule());
        Queue::assertNothingPushed();
    }

    public function test_the_markers_are_configurable(): void
    {
        config([
            'sso.release.channel' => null,
            'app.url' => 'https://crew.rc.example.com',
            'sso.release.channel_host_markers' => ['.rc.'],
        ]);

        $this->assertSame('.rc.', ScheduleGuard::mismatchedHostMarker());

        config(['app.url' => 'https://crew-beta.example.com']);

        $this->assertNull(ScheduleGuard::mismatchedHostMarker());
    }

    public function test_the_copy_keeps_every_entry_and_setting(): void
    {
        $plain = new Schedule('America/New_York');
        $plain->command('inspire')->hourly();
        $plain->call(fn () => null)->daily();

        $guarded = ScheduleGuard::guard($plain);

        $this->assertInstanceOf(ChannelGuardedSchedule::class, $guarded);
        $this->assertSame($plain->events(), $guarded->events());
        $this->assertSame(['0 * * * *', '0 0 * * *'], array_map(fn (Event $e): string => $e->expression, $guarded->events()));

        $guarded->command('about')->everyFiveMinutes();
        $this->assertSame('America/New_York', $guarded->events()[2]->timezone);
        $this->assertSame($guarded, ScheduleGuard::guard($guarded));
    }

    public function test_an_install_failure_is_logged_once(): void
    {
        Log::spy();

        ScheduleGuard::reportInstallFailure(new RuntimeException('x'));
        ScheduleGuard::reportInstallFailure(new RuntimeException('y'));

        Log::shouldHaveReceived('warning')->once();
    }
}
