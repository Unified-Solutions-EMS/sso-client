<?php

namespace Unified\SsoClient\Tests\Feature\Health;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Unified\SsoClient\Health\SlowQueryRecorder;
use Unified\SsoClient\Health\SqlNormalizer;
use Unified\SsoClient\Tests\TestCase;

class SlowQueryRecorderTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.core_api_key', 'core-key');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('sso.health.slow_query_ms', 500);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/reports/slow', function () {
            event(new QueryExecuted("select * from `runs` where `agency` = 'Gotham EMS' and `id` = ?", ['secret-binding'], 900.0, DB::connection()));

            return 'done';
        })->name('reports.slow');
    }

    private function recorder(): SlowQueryRecorder
    {
        return $this->app->make(SlowQueryRecorder::class);
    }

    private function runQuery(string $sql, float $ms, array $bindings = []): void
    {
        event(new QueryExecuted($sql, $bindings, $ms, DB::connection()));
    }

    public function test_queries_under_the_threshold_are_ignored(): void
    {
        $this->runQuery('select * from `users` where `id` = ?', 499.9);
        $this->recorder()->flush();

        $this->assertSame(0, SlowQueryRecorder::report()['total_count']);
    }

    public function test_slow_queries_are_counted_exactly_and_grouped_by_shape(): void
    {
        $this->runQuery("select * from `users` where `name` = 'O''Brien' and `created_at` > '2026-12-01 10:00:00'", 600, ['Jane']);
        $this->runQuery("select * from `users` where `name` = 'Smith' and `created_at` > '2025-01-31'", 1200);
        $this->runQuery('select * from `users` where `id` in (1, 2, 3, 4)', 700);
        $this->recorder()->enterCommand('reports:nightly');
        $this->runQuery('select * from `users` where `id` in (5)', 800);
        $this->recorder()->leaveCommand();

        $report = SlowQueryRecorder::report();

        $this->assertSame(4, $report['total_count']);
        $this->assertSame(3300.0, $report['total_ms']);
        $this->assertSame(3, $report['distinct_statements']);

        $top = $report['top'][0];
        $this->assertSame('select * from `users` where `name` = ? and `created_at` > ?', $top['sql']);
        $this->assertSame('unknown', $top['context']);
        $this->assertSame(2, $top['count']);
        $this->assertSame(1800.0, $top['total_ms']);
        $this->assertSame(900.0, $top['avg_ms']);
        $this->assertSame(1200.0, $top['max_ms']);
        $this->assertSame(1200.0, $top['p95_ms']);

        $contexts = array_column($report['top'], 'context', 'total_ms');
        $this->assertSame('command: reports:nightly', $contexts['800']);

        $json = json_encode($report);
        foreach (['Brien', 'Smith', '2026', '2025', 'Jane'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }

    public function test_a_request_records_its_route_and_flushes_at_the_end(): void
    {
        $this->get('/reports/slow')->assertOk();

        $report = SlowQueryRecorder::report();

        $this->assertSame(1, $report['total_count']);
        $this->assertSame('route: reports.slow', $report['top'][0]['context']);
        $this->assertSame('select * from `runs` where `agency` = ? and `id` = ?', $report['top'][0]['sql']);
        $this->assertStringNotContainsString('Gotham', json_encode($report));
        $this->assertStringNotContainsString('secret-binding', json_encode($report));

        $this->withToken('core-key')->getJson('/api/internal/health')
            ->assertJsonPath('slow_queries.total_count', 1)
            ->assertJsonPath('slow_queries.top.0.context', 'route: reports.slow');
    }

    public function test_the_threshold_is_configurable(): void
    {
        $this->recorder()->thresholdMs = 100;

        $this->runQuery('select 1', 150);
        $this->recorder()->flush();

        $this->assertSame(1, SlowQueryRecorder::report()['total_count']);
    }

    public function test_distinct_statements_are_capped_and_the_total_stays_exact(): void
    {
        $recorder = new SlowQueryRecorder(500, 5);

        for ($i = 0; $i < 12; $i++) {
            $recorder->record(new QueryExecuted("select * from `table_{$i}`", [], 600 + $i * 10, DB::connection()));
        }

        $recorder->flush();

        for ($i = 0; $i < 3; $i++) {
            $recorder->record(new QueryExecuted("select * from `later_{$i}`", [], 5000, DB::connection()));
        }

        $recorder->flush();

        $report = SlowQueryRecorder::report();

        $this->assertSame(5, $report['distinct_statements']);
        $this->assertSame(15, $report['total_count']);
        $this->assertSame(array_sum(array_map(fn (int $i): int => 600 + $i * 10, range(0, 11))) + 15000.0, $report['total_ms']);
        $this->assertSame('select * from `later_0`', $report['top'][0]['sql']);
    }

    public function test_the_top_twenty_by_total_time(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->runQuery("select * from `t{$i}x`", 1000 + $i);
        }

        $this->recorder()->flush();

        $report = SlowQueryRecorder::report();

        $this->assertSame(25, $report['distinct_statements']);
        $this->assertCount(20, $report['top']);
        $this->assertSame('select * from `t24x`', $report['top'][0]['sql']);
        $this->assertSame('select * from `t5x`', $report['top'][19]['sql']);
    }

    public function test_the_p95_is_approximate_from_buckets(): void
    {
        for ($i = 0; $i < 95; $i++) {
            $this->runQuery('select * from `runs`', 600);
        }

        for ($i = 0; $i < 5; $i++) {
            $this->runQuery('select * from `runs`', 9000);
        }

        $this->recorder()->flush();

        $top = SlowQueryRecorder::report()['top'][0];

        $this->assertSame(100, $top['count']);
        $this->assertSame(750.0, $top['p95_ms']);
        $this->assertSame(9000.0, $top['max_ms']);
    }

    public function test_slots_are_per_channel(): void
    {
        $this->runQuery('select 1', 900);
        $this->recorder()->flush();

        config(['sso.release.channel' => 'beta']);

        $this->assertSame(0, SlowQueryRecorder::report()['total_count']);
    }

    public function test_it_never_throws_when_the_cache_is_broken(): void
    {
        config(['cache.default' => 'missing-store']);

        $this->runQuery('select 1', 900);
        $this->recorder()->flush();

        $this->addToAssertionCount(1);
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['sso.health.slow_queries' => false]);

        $this->assertNull(SlowQueryRecorder::register(new Dispatcher($this->app)));
        $this->withToken('core-key')->getJson('/api/internal/health')->assertJsonPath('slow_queries', null);
    }

    public function test_normalization_cap_and_literals(): void
    {
        $this->assertSame(SqlNormalizer::MAX_LENGTH, mb_strlen(SqlNormalizer::normalize('select '.str_repeat('`a`, ', 200).'1')));
        $this->assertSame('select * from `t1` where `users_2fa` = ? and x = ?', SqlNormalizer::normalize('select * from `t1` where `users_2fa` = 42 and x = 0x1F'));
        $this->assertSame('insert into `t` (`a`, `b`) values (?)', SqlNormalizer::normalize("insert into `t` (`a`, `b`) values (?, ?), (?, ?), ('x', 2)"));
        $this->assertSame('select * from ? where a = ?', SqlNormalizer::normalize('select * from "Jane" where a = 1', 'mysql'));
        $this->assertSame('select * from "users" where a = ?', SqlNormalizer::normalize('select * from "users" where a = 1', 'sqlite'));
        $this->assertSame('select * from `notes` where body like ?', SqlNormalizer::normalize("select * from `notes` where body like '%it\\'s Jane%'"));
    }

    /**
     * The listener runs on every query in every app. Measured here against
     * a dispatcher with no listener, 200,000 dispatches each; the cost per
     * query under the threshold is the difference. Asserted loosely (CI
     * machines vary); the PR records the measured figure.
     */
    public function test_overhead_below_the_threshold_is_tiny(): void
    {
        $event = new QueryExecuted('select * from `users` where `id` = ?', [1], 3.2, DB::connection());
        $plain = new Dispatcher($this->app);
        $plain->listen('unrelated', fn () => null);
        $recorded = new Dispatcher($this->app);
        SlowQueryRecorder::register($recorded);

        $iterations = 200_000;
        $measure = function (Dispatcher $events) use ($event, $iterations): float {
            $started = hrtime(true);

            for ($i = 0; $i < $iterations; $i++) {
                $events->dispatch($event);
            }

            return (hrtime(true) - $started) / $iterations;
        };

        $measure($plain);
        $measure($recorded);
        $base = min($measure($plain), $measure($plain));
        $with = min($measure($recorded), $measure($recorded));
        $overheadNs = max(0.0, $with - $base);

        fwrite(STDERR, sprintf("\nSlowQueryRecorder overhead below threshold: %.0f ns per query (dispatch alone %.0f ns)\n", $overheadNs, $base));

        $this->assertLessThan(5_000, $overheadNs);
        $this->assertSame(0, SlowQueryRecorder::report()['total_count']);
    }
}
