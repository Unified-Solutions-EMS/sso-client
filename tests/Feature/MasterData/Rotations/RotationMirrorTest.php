<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Rotations;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Unified\SsoClient\MasterData\MasterDataRegistry;
use Unified\SsoClient\MasterData\Rotations\RotationMirror;
use Unified\SsoClient\MasterData\Rotations\RotationProjection;
use Unified\SsoClient\MasterData\Rotations\StandardRotationProjection;
use Unified\SsoClient\Rotations\MirroredRotations;
use Unified\SsoClient\Settings\SettingEntity;
use Unified\SsoClient\Tests\Feature\MasterData\MasterDataTestCase;
use Unified\SsoClient\Trial\TrialMirrorCleaner;

/**
 * rotations on the package's sso_rotations + blocks + assignments read
 * model: rotation.* webhooks, children in place, the resync, the reader
 * (MirroredRotations, one company only), the push through the projection
 * and the trial purge.
 */
class RotationMirrorTest extends MasterDataTestCase
{
    private int $companyId;

    private int $otherCompanyId;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sso.master_data.rotations', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        (require __DIR__.'/../../../../database/master-data/2026_10_17_100000_create_or_extend_rotations_mirror.php')->up();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyId = $this->company(70);
        $this->otherCompanyId = $this->company(71);
    }

    /**
     * A 24/48 with Medic 1 at day 0 and a person at day 1.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function rotation(int $id, string $name, array $overrides = []): array
    {
        return array_replace([
            'id' => $id,
            'uuid' => "r-{$id}",
            'name' => $name,
            'description' => null,
            'cycle_days' => 3,
            'anchor_date' => '2026-01-05',
            'pattern' => '24 on / 48 off',
            'blocks' => [
                ['id' => 501, 'uuid' => 'b-501', 'day_index' => 0, 'start_time' => '07:00', 'duration_minutes' => 1440, 'label' => null, 'sort_order' => 0],
            ],
            'assignments' => [
                ['id' => 601, 'uuid' => 'a-601', 'assignable_type' => 'unit', 'unit_id' => 801, 'user_id' => null, 'name' => 'Medic 1', 'start_day_index' => 0, 'starts_on' => '2026-01-01', 'ends_on' => null, 'is_active' => true],
                ['id' => 602, 'uuid' => 'a-602', 'assignable_type' => 'user', 'unit_id' => null, 'user_id' => 9001, 'name' => 'Pat Smith', 'start_day_index' => 1, 'starts_on' => '2026-01-01', 'ends_on' => null, 'is_active' => true],
            ],
            'source_app' => null,
            'is_active' => true,
            'sort_order' => 0,
            'updated_at' => '2026-10-16T12:00:00+00:00',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function deliver(string $event, array $record, int $ssoCompanyId = 70): TestResponse
    {
        return $this->postWebhook($event, ['company' => ['id' => $ssoCompanyId, 'timezone' => 'America/New_York'], 'rotation' => $record, 'updated_at' => $record['updated_at']]);
    }

    private function mirroredRotation(int $companyId, int $ssoId): ?object
    {
        return DB::table('sso_rotations')->where('company_id', $companyId)->where('sso_rotation_id', $ssoId)->first();
    }

    public function test_a_webhook_writes_the_rotation_with_its_blocks_and_assignments(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'))
            ->assertOk()->assertJson(['status' => 'ok', 'result' => 'created']);

        $row = $this->mirroredRotation($this->companyId, 301);
        $this->assertSame(['24/48 Blue', 3, '2026-01-05', '24 on / 48 off'], [$row->name, (int) $row->cycle_days, substr((string) $row->anchor_date, 0, 10), $row->pattern]);

        $block = DB::table('sso_rotation_blocks')->where('rotation_id', $row->id)->first();
        $this->assertSame([501, 0, '07:00', 1440], [(int) $block->sso_rotation_block_id, (int) $block->day_index, $block->start_time, (int) $block->duration_minutes]);

        $assignments = DB::table('sso_rotation_assignments')->where('rotation_id', $row->id)->orderBy('id')->get();
        $this->assertSame(['unit', 801, null, 0], [$assignments[0]->assignable_type, (int) $assignments[0]->sso_unit_id, $assignments[0]->sso_user_id, (int) $assignments[0]->start_day_index]);
        $this->assertSame(['user', null, 9001, 1], [$assignments[1]->assignable_type, $assignments[1]->sso_unit_id, (int) $assignments[1]->sso_user_id, (int) $assignments[1]->start_day_index]);
    }

    public function test_children_are_edited_in_place_and_removed_ones_are_deleted(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'));
        $rotationId = (int) $this->mirroredRotation($this->companyId, 301)->id;
        $blockId = (int) DB::table('sso_rotation_blocks')->value('id');

        $this->deliver('rotation.updated', $this->rotation(301, '24/48 Blue', [
            'updated_at' => '2026-10-16T13:00:00+00:00',
            'blocks' => [['id' => 501, 'day_index' => 0, 'start_time' => '08:00', 'duration_minutes' => 1440]],
            'assignments' => [['id' => 601, 'assignable_type' => 'unit', 'unit_id' => 801, 'start_day_index' => 2, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_active' => true]],
        ]))->assertJson(['result' => 'updated']);

        $this->assertSame([$blockId, '08:00'], [(int) DB::table('sso_rotation_blocks')->value('id'), DB::table('sso_rotation_blocks')->value('start_time')]);
        $assignments = DB::table('sso_rotation_assignments')->where('rotation_id', $rotationId)->get();
        $this->assertCount(1, $assignments, 'A person SSO took off the rotation is not left on duty here.');
        $this->assertSame([2, '2026-12-31'], [(int) $assignments[0]->start_day_index, substr((string) $assignments[0]->ends_on, 0, 10)]);
    }

    public function test_stale_deliveries_are_ignored_batches_upsert_and_deactivation_turns_off(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue', ['updated_at' => '2026-10-16T13:00:00+00:00']));
        $this->deliver('rotation.updated', $this->rotation(301, 'Old', ['updated_at' => '2026-10-16T12:00:00+00:00']))->assertJson(['status' => 'stale']);
        $this->assertSame('24/48 Blue', $this->mirroredRotation($this->companyId, 301)->name);

        $this->postWebhook('rotation.batch_updated', [
            'company' => ['id' => 70, 'timezone' => 'America/New_York'],
            'ids' => [302, 303],
            'rotations' => [$this->rotation(302, 'Kelly', ['cycle_days' => 9, 'assignments' => []]), $this->rotation(303, 'Days', ['cycle_days' => 1, 'assignments' => []])],
        ])->assertJson(['status' => 'ok', 'counts' => ['created' => 2]]);
        $this->assertSame(9, (int) $this->mirroredRotation($this->companyId, 302)->cycle_days);

        $this->deliver('rotation.deactivated', $this->rotation(301, '24/48 Blue', ['is_active' => false, 'updated_at' => '2026-10-16T14:00:00+00:00']))->assertJson(['result' => 'updated']);
        $this->assertFalse((bool) $this->mirroredRotation($this->companyId, 301)->is_active);
        $this->assertSame(3, DB::table('sso_rotations')->count());
    }

    public function test_a_disabled_entity_is_ignored(): void
    {
        config(['sso.master_data.rotations' => false]);

        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'))
            ->assertJson(['status' => 'ignored', 'reason' => 'master_data.rotations disabled']);
        $this->assertSame(0, DB::table('sso_rotations')->count());
    }

    public function test_resync_turns_off_dropped_rotations_and_is_idempotent(): void
    {
        $dropped = (int) DB::table('sso_rotations')->insertGetId(['company_id' => $this->companyId, 'name' => 'Gone', 'cycle_days' => 1, 'sso_rotation_id' => 399]);

        Http::fake(['sso.test/api/internal/companies/70/rotations' => Http::response([
            'company' => ['id' => 70, 'timezone' => 'America/New_York'],
            'rotations' => [$this->rotation(301, '24/48 Blue')],
        ])]);

        $this->artisan('sso:resync-master-data', ['entity' => 'rotations'])
            ->expectsOutputToContain('created=1 updated=0 linked=0 unchanged=0 deactivated=1')
            ->assertSuccessful();
        $this->assertFalse((bool) DB::table('sso_rotations')->where('id', $dropped)->value('is_active'));

        $this->artisan('sso:resync-master-data', ['entity' => 'rotations'])
            ->expectsOutputToContain('created=0 updated=0 linked=0 unchanged=1 deactivated=0')
            ->assertSuccessful();
        $this->assertSame(2, DB::table('sso_rotation_assignments')->count());
    }

    public function test_the_reader_expands_the_mirror_for_one_company_only(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'));
        $this->deliver('rotation.created', $this->rotation(311, 'Other agency', [
            'blocks' => [['id' => 511, 'day_index' => 0, 'start_time' => '06:00', 'duration_minutes' => 600]],
            'assignments' => [['id' => 611, 'assignable_type' => 'unit', 'unit_id' => 801, 'start_day_index' => 0, 'starts_on' => '2026-01-01', 'is_active' => true]],
        ]), 71);

        $reader = app(MirroredRotations::class);

        $unit = $reader->windows($this->companyId, '2026-01-05', '2026-01-07', 'America/New_York', ssoUnitId: 801);
        $this->assertSame([['2026-01-05', '2026-01-05T07:00:00-05:00', '2026-01-06T07:00:00-05:00', 301, 601]], array_map(
            fn (array $window): array => [$window['date'], $window['starts_at'], $window['ends_at'], $window['rotation_id'], $window['assignment_id']],
            $unit,
        ), 'The other company holds an assignment for the same SSO unit id; it never shows here.');

        $person = $reader->windows($this->companyId, '2026-01-05', '2026-01-07', 'America/New_York', ssoUserId: 9001);
        $this->assertSame(['2026-01-04', '2026-01-07'], array_column($person, 'date'), 'Start day 1 at the anchor: on the day before (running into the range) and two days later.');

        $this->assertSame(['24/48 Blue'], array_column($reader->options($this->companyId), 'name'));
        $this->assertNull($reader->rotation($this->companyId, 311));
        $this->assertSame(['2026-01-05', '2026-01-08'], array_column($reader->patternWindows($this->companyId, 301, 0, '2026-01-05', '2026-01-08', 'America/New_York'), 'date'));

        $this->deliver('rotation.deactivated', $this->rotation(301, '24/48 Blue', ['is_active' => false, 'updated_at' => '2026-10-16T13:00:00+00:00']));
        $this->assertSame([], $reader->windows($this->companyId, '2026-01-05', '2026-01-07', 'America/New_York'));
    }

    public function test_all_reads_every_rotation_of_one_company_in_three_queries_and_probes_the_schema_once(): void
    {
        foreach ([301 => 'C Shift', 302 => 'A Shift', 303 => 'B Shift'] as $id => $name) {
            $this->deliver('rotation.created', $this->rotation($id, $name));
        }
        $this->deliver('rotation.deactivated', $this->rotation(303, 'B Shift', ['is_active' => false, 'updated_at' => '2026-10-16T13:00:00+00:00']));
        $this->deliver('rotation.created', $this->rotation(311, 'Other agency'), 71);

        $reader = app(MirroredRotations::class);
        $reader->available();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $all = $reader->all($this->companyId);
        $this->assertCount(3, DB::getQueryLog(), 'One query for the rotations, one for their blocks, one for their assignments.');

        $this->assertSame(['A Shift', 'C Shift'], array_column($all, 'name'));
        $this->assertSame($reader->rotation($this->companyId, 301), $all[1]);
        $this->assertSame(['A Shift', 'B Shift', 'C Shift'], array_column($reader->all($this->companyId, activeOnly: false), 'name'));

        DB::flushQueryLog();
        $reader->available();
        $reader->options($this->companyId);
        $reader->rotation($this->companyId, 301);
        $this->assertCount(4, DB::getQueryLog(), 'options() is one query and rotation() three; neither probes the schema again.');
    }

    public function test_the_push_sends_the_projection_rows_and_links_through_it(): void
    {
        config(['sso.master_data.rotations' => false]);
        $projection = new class extends StandardRotationProjection
        {
            /** @var list<array{int|string, int, array<string, int>}> */
            public array $linked = [];

            public function pushRotations(int $localCompanyId): array
            {
                return [[
                    'local_id' => 12,
                    'name' => str_repeat('A', 105),
                    'cycle_days' => 21,
                    'anchor_date' => '2026-01-05',
                    'blocks' => [['day_index' => 0, 'start_time' => '07:00', 'duration_minutes' => 1440]],
                    'assignments' => [['local_id' => 't12', 'unit_sso_id' => 801, 'start_day_index' => 0]],
                ]];
            }

            public function linkPushed(int $localCompanyId, int|string $localId, int $ssoId, array $assignments): ?string
            {
                $this->linked[] = [$localId, $ssoId, $assignments];

                return null;
            }
        };
        $this->app->instance(RotationProjection::class, $projection);

        Http::fake(['sso.test/api/internal/companies/70/rotations/import' => Http::response([
            'created' => 1, 'matched' => 0, 'filled' => [], 'partial' => [], 'invalid' => [], 'conflicts' => [],
            'unresolved_units' => [['local_id' => '12', 'name' => 'A', 'unit_sso_id' => 801, 'unit_local_id' => null, 'reason' => 'turned_off_in_sso']],
            'unknown_users' => [],
            'mapping' => ['12' => ['sso_id' => 301, 'updated_at' => '2026-10-16T12:00:00+00:00', 'assignments' => ['t12' => 601]]],
        ])]);

        $this->artisan('sso:push-master-data', ['entity' => 'rotations', '--company' => '70'])
            ->expectsOutputToContain('cut to its first 100 characters')
            ->expectsOutputToContain('linked=1 link_collisions=0 invalid=0 filled=0 partial=0 unresolved_units=1')
            ->expectsOutputToContain('SSO could not assign these rotations to their unit')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request['app_slug'] === 'crew-scheduling' && mb_strlen($request['rotations'][0]['name']) === 100 && $request['rotations'][0]['cycle_days'] === 21);
        $this->assertSame([[12, 301, ['t12' => 601]]], $projection->linked);
    }

    public function test_the_standard_projection_has_nothing_to_push(): void
    {
        $this->artisan('sso:push-master-data', ['entity' => 'rotations', '--company' => '70'])
            ->expectsOutputToContain('no local rotations to send')
            ->assertSuccessful();
    }

    public function test_the_trial_purge_removes_listed_sample_rotations_with_their_children(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'));
        $this->deliver('rotation.created', $this->rotation(302, 'Kept', ['blocks' => [], 'assignments' => []]));

        $report = app(TrialMirrorCleaner::class)->clean($this->companyId, ['rotations' => [301]]);

        $this->assertSame(['deleted' => 1, 'deactivated' => 0, 'kept' => 0, 'missing' => 0], $report['rotations']);
        $this->assertNull($this->mirroredRotation($this->companyId, 301));
        $this->assertNotNull($this->mirroredRotation($this->companyId, 302));
        $this->assertSame(0, DB::table('sso_rotation_blocks')->count() + DB::table('sso_rotation_assignments')->count());
    }

    public function test_color_and_show_on_calendar_are_mirrored_and_a_change_to_either_is_an_update(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue', ['color' => '#e60b0b', 'show_on_calendar' => true]))
            ->assertJson(['result' => 'created']);

        $row = $this->mirroredRotation($this->companyId, 301);
        $this->assertSame(['#e60b0b', true], [$row->color, (bool) $row->show_on_calendar]);

        $this->deliver('rotation.updated', $this->rotation(301, '24/48 Blue', ['color' => '#e60b0b', 'show_on_calendar' => true]))
            ->assertJson(['result' => 'unchanged']);

        $this->deliver('rotation.updated', $this->rotation(301, '24/48 Blue', ['color' => '#1d4ed8', 'show_on_calendar' => true]))
            ->assertJson(['result' => 'updated']);
        $this->assertSame('#1d4ed8', $this->mirroredRotation($this->companyId, 301)->color);

        $this->deliver('rotation.updated', $this->rotation(301, '24/48 Blue', ['color' => '#1d4ed8', 'show_on_calendar' => false]))
            ->assertJson(['result' => 'updated']);
        $this->assertFalse((bool) $this->mirroredRotation($this->companyId, 301)->show_on_calendar);
    }

    public function test_a_missing_flag_is_off_and_a_color_that_is_not_a_hex_is_dropped(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'))->assertJson(['result' => 'created']);
        $this->deliver('rotation.created', $this->rotation(302, 'Kelly', ['color' => 'red', 'assignments' => []]))->assertJson(['result' => 'created']);

        $this->assertSame([null, false], [$this->mirroredRotation($this->companyId, 301)->color, (bool) $this->mirroredRotation($this->companyId, 301)->show_on_calendar]);
        $this->assertNull($this->mirroredRotation($this->companyId, 302)->color);
    }

    public function test_resync_carries_color_and_show_on_calendar(): void
    {
        Http::fake(['sso.test/api/internal/companies/70/rotations' => Http::sequence()
            ->push(['company' => ['id' => 70, 'timezone' => 'America/New_York'], 'rotations' => [$this->rotation(301, '24/48 Blue', ['color' => '#e60b0b', 'show_on_calendar' => true])]])
            ->push(['company' => ['id' => 70, 'timezone' => 'America/New_York'], 'rotations' => [$this->rotation(301, '24/48 Blue', ['color' => '#16a34a', 'show_on_calendar' => true])]]),
        ]);

        $this->artisan('sso:resync-master-data', ['entity' => 'rotations'])
            ->expectsOutputToContain('created=1 updated=0')
            ->assertSuccessful();
        $this->assertSame(['#e60b0b', true], [$this->mirroredRotation($this->companyId, 301)->color, (bool) $this->mirroredRotation($this->companyId, 301)->show_on_calendar]);

        $this->artisan('sso:resync-master-data', ['entity' => 'rotations'])
            ->expectsOutputToContain('created=0 updated=1')
            ->assertSuccessful();
        $this->assertSame('#16a34a', $this->mirroredRotation($this->companyId, 301)->color);
    }

    public function test_the_reader_returns_color_and_show_on_calendar(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue', ['color' => '#e60b0b', 'show_on_calendar' => true]));
        $this->deliver('rotation.created', $this->rotation(302, 'Kelly', ['assignments' => []]));

        $reader = app(MirroredRotations::class);

        $this->assertSame(
            [['24/48 Blue', '#e60b0b', true], ['Kelly', null, false]],
            array_map(fn (array $option): array => [$option['name'], $option['color'], $option['show_on_calendar']], $reader->options($this->companyId)),
        );

        $rotation = $reader->rotation($this->companyId, 301);
        $this->assertSame(['#e60b0b', true], [$rotation['color'], $rotation['show_on_calendar']]);
        $this->assertSame([null, false], [$reader->rotation($this->companyId, 302)['color'], $reader->rotation($this->companyId, 302)['show_on_calendar']]);
    }

    public function test_the_import_payload_passes_color_and_show_on_calendar_through_only_when_given(): void
    {
        $this->app->instance(RotationProjection::class, new class extends StandardRotationProjection
        {
            public function pushRotations(int $localCompanyId): array
            {
                return [
                    ['local_id' => 12, 'name' => 'A shift', 'cycle_days' => 3, 'anchor_date' => '2026-01-05', 'color' => '#e60b0b', 'show_on_calendar' => true, 'blocks' => []],
                    ['local_id' => 13, 'name' => 'B shift', 'cycle_days' => 3, 'anchor_date' => '2026-01-06', 'blocks' => []],
                ];
            }
        });

        $mirror = app(MasterDataRegistry::class)->mirror('rotations');
        $this->assertInstanceOf(RotationMirror::class, $mirror);

        $rotations = $mirror->buildImportPayload($this->companyId)['payload']['rotations'];

        $this->assertSame(['#e60b0b', true], [$rotations[0]['color'], $rotations[0]['show_on_calendar']]);
        $this->assertArrayNotHasKey('color', $rotations[1]);
        $this->assertArrayNotHasKey('show_on_calendar', $rotations[1]);
    }

    public function test_the_upgrade_stub_adds_the_columns_to_a_table_published_before_them(): void
    {
        Schema::table('sso_rotations', function (Blueprint $table): void {
            $table->dropColumn(['color', 'show_on_calendar']);
        });
        DB::table('sso_rotations')->insert(['company_id' => $this->companyId, 'name' => 'Existing', 'cycle_days' => 1, 'sso_rotation_id' => 399]);

        $stub = require __DIR__.'/../../../../database/master-data/2026_10_27_100000_add_color_and_calendar_to_rotations_mirror.php';
        $stub->up();
        $stub->up();

        $this->assertTrue(Schema::hasColumns('sso_rotations', ['color', 'show_on_calendar']));
        $row = $this->mirroredRotation($this->companyId, 399);
        $this->assertSame([null, false], [$row->color, (bool) $row->show_on_calendar]);
    }

    private function runTimelessBlocksStub(): void
    {
        (require __DIR__.'/../../../../database/master-data/2026_12_07_100000_allow_rotation_blocks_without_times.php')->up();
    }

    /**
     * The block columns a reader cares about, without ids and timestamps.
     *
     * @return list<array<string, mixed>>
     */
    private function blockColumns(): array
    {
        return DB::table('sso_rotation_blocks')->orderBy('sso_rotation_block_id')->get()
            ->map(fn (object $block): array => [
                'sso_rotation_block_id' => (int) $block->sso_rotation_block_id,
                'uuid' => $block->uuid,
                'day_index' => (int) $block->day_index,
                'start_time' => $block->start_time,
                'duration_minutes' => (int) $block->duration_minutes,
                'label' => $block->label,
                'sort_order' => (int) $block->sort_order,
            ])->all();
    }

    public function test_the_timeless_stub_loosens_the_times_adds_span_days_and_runs_twice(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'));
        $before = $this->blockColumns();

        $this->runTimelessBlocksStub();
        $this->runTimelessBlocksStub();

        $this->assertTrue(Schema::hasColumn('sso_rotation_blocks', 'span_days'));
        $this->assertSame($before, $this->blockColumns(), 'The stub rewrites no row.');
        $this->assertNull(DB::table('sso_rotation_blocks')->value('span_days'));

        DB::table('sso_rotation_blocks')->insert(['rotation_id' => (int) $this->mirroredRotation($this->companyId, 301)->id, 'day_index' => 1, 'start_time' => null, 'duration_minutes' => null]);
        $this->assertSame(1, DB::table('sso_rotation_blocks')->whereNull('start_time')->whereNull('duration_minutes')->count());
    }

    public function test_the_timeless_stub_does_nothing_without_the_rotations_mirror(): void
    {
        Schema::drop('sso_rotation_blocks');

        $this->runTimelessBlocksStub();

        $this->assertFalse(Schema::hasTable('sso_rotation_blocks'));
    }

    public function test_an_old_format_payload_mirrors_and_expands_exactly_as_before_the_stub(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'));
        $reader = app(MirroredRotations::class);
        $blocks = $this->blockColumns();
        $windows = $reader->windows($this->companyId, '2026-01-01', '2026-01-31', 'America/New_York');

        $this->runTimelessBlocksStub();

        $this->deliver('rotation.updated', $this->rotation(301, '24/48 Blue'))->assertJson(['result' => 'unchanged']);
        $this->assertSame($blocks, $this->blockColumns());
        $this->assertSame($windows, app(MirroredRotations::class)->windows($this->companyId, '2026-01-01', '2026-01-31', 'America/New_York'));

        DB::table('sso_rotation_blocks')->delete();
        DB::table('sso_rotation_assignments')->delete();
        DB::table('sso_rotations')->delete();
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Blue'))->assertJson(['result' => 'created']);
        $this->assertSame($blocks, $this->blockColumns(), 'A fresh delivery of today\'s payload stores the same block.');
        $this->assertNull(DB::table('sso_rotation_blocks')->value('span_days'));
    }

    public function test_a_block_without_a_time_is_stored_without_one_and_only_days_list_it(): void
    {
        $this->runTimelessBlocksStub();

        $this->deliver('rotation.created', $this->rotation(301, '24/48 Days', [
            'blocks' => [['id' => 501, 'day_index' => 0, 'label' => null, 'sort_order' => 0]],
        ]))->assertJson(['result' => 'created']);

        $block = DB::table('sso_rotation_blocks')->first();
        $this->assertSame([null, null, null], [$block->start_time, $block->duration_minutes, $block->span_days], 'Never 00:00 for 0 minutes.');

        $reader = app(MirroredRotations::class);
        $this->assertSame([['day_index' => 0, 'start_time' => null, 'duration_minutes' => null, 'span_days' => null, 'label' => null]], $reader->rotation($this->companyId, 301)['blocks']);
        $this->assertSame([], $reader->windows($this->companyId, '2026-01-05', '2026-01-10', 'America/New_York'));

        $days = $reader->days($this->companyId, '2026-01-05', '2026-01-10');
        $this->assertSame(
            [['2026-01-05', 601, 801, null, 1], ['2026-01-07', 602, null, 9001, 1], ['2026-01-08', 601, 801, null, 1], ['2026-01-10', 602, null, 9001, 1]],
            array_map(fn (array $day): array => [$day['date'], $day['assignment_id'], $day['unit_id'], $day['user_id'], $day['span_days']], $days),
        );
        $this->assertSame(['2026-01-05', '2026-01-08'], array_column($reader->days($this->companyId, '2026-01-05', '2026-01-10', ssoUnitId: 801), 'date'));
        $this->assertSame(['2026-01-07', '2026-01-10'], array_column($reader->days($this->companyId, '2026-01-05', '2026-01-10', ssoUserId: 9001), 'date'));
        $this->assertSame([], $reader->days($this->companyId, '2026-01-05', '2026-01-10', ssoRotationId: 999));
        $this->assertSame(
            [['date' => '2026-01-07', 'day_index' => 0, 'label' => null, 'span_days' => 1], ['date' => '2026-01-10', 'day_index' => 0, 'label' => null, 'span_days' => 1]],
            $reader->patternDays($this->companyId, 301, 1, '2026-01-05', '2026-01-10'),
        );
        $this->assertSame([], $reader->patternDays($this->companyId, 999, 0, '2026-01-05', '2026-01-10'));
    }

    public function test_a_mixed_rotation_keeps_its_timed_blocks_and_lists_every_day(): void
    {
        $this->runTimelessBlocksStub();

        $this->deliver('rotation.created', $this->rotation(301, 'Days and nights', [
            'cycle_days' => 2,
            'blocks' => [
                ['id' => 501, 'day_index' => 0, 'start_time' => '07:00', 'duration_minutes' => 720, 'label' => 'Day'],
                ['id' => 502, 'day_index' => 1, 'start_time' => null, 'duration_minutes' => null, 'span_days' => 2, 'label' => 'Night'],
            ],
            'assignments' => [['id' => 601, 'assignable_type' => 'unit', 'unit_id' => 801, 'start_day_index' => 0, 'starts_on' => '2026-01-06', 'ends_on' => '2026-01-09', 'is_active' => true]],
        ]));

        $reader = app(MirroredRotations::class);

        $this->assertSame([['2026-01-07', '2026-01-07T07:00:00-05:00'], ['2026-01-09', '2026-01-09T07:00:00-05:00']], array_map(
            fn (array $window): array => [$window['date'], $window['starts_at']],
            $reader->windows($this->companyId, '2026-01-05', '2026-01-10', 'America/New_York'),
        ), 'starts_on 01-06 and ends_on 01-09 leave the day blocks of 01-07 and 01-09; the untimed nights have no window.');

        $this->assertSame(
            [['2026-01-06', 'Night', 2], ['2026-01-07', 'Day', 1], ['2026-01-08', 'Night', 2], ['2026-01-09', 'Day', 1]],
            array_map(fn (array $day): array => [$day['date'], $day['label'], $day['span_days']], $reader->days($this->companyId, '2026-01-05', '2026-01-10')),
        );
    }

    public function test_span_days_is_kept_only_from_one_to_four(): void
    {
        $this->runTimelessBlocksStub();

        $this->deliver('rotation.created', $this->rotation(301, 'Spans', [
            'blocks' => [
                ['id' => 501, 'day_index' => 0, 'span_days' => 2],
                ['id' => 502, 'day_index' => 1, 'span_days' => 4],
                ['id' => 503, 'day_index' => 2, 'span_days' => 9],
                ['id' => 504, 'day_index' => 2, 'span_days' => 0],
            ],
        ]));

        $this->assertSame([2, 4, null, null], DB::table('sso_rotation_blocks')->orderBy('sso_rotation_block_id')->pluck('span_days')->map(fn (mixed $span): ?int => $span === null ? null : (int) $span)->all());

        $this->deliver('rotation.updated', $this->rotation(301, 'Spans', [
            'updated_at' => '2026-10-16T13:00:00+00:00',
            'blocks' => [['id' => 501, 'day_index' => 0, 'span_days' => 3]],
        ]))->assertJson(['result' => 'updated']);
        $this->assertSame(3, (int) DB::table('sso_rotation_blocks')->value('span_days'));
    }

    public function test_before_the_stub_a_block_without_a_time_falls_back_instead_of_failing(): void
    {
        $this->deliver('rotation.created', $this->rotation(301, '24/48 Days', [
            'blocks' => [['id' => 501, 'day_index' => 0, 'span_days' => 2]],
        ]))->assertOk()->assertJson(['result' => 'created']);

        $block = DB::table('sso_rotation_blocks')->first();
        $this->assertSame(['00:00', 0], [$block->start_time, (int) $block->duration_minutes]);
        $this->assertFalse(Schema::hasColumn('sso_rotation_blocks', 'span_days'));
        $this->assertNull(app(MirroredRotations::class)->rotation($this->companyId, 301)['blocks'][0]['span_days']);
    }

    public function test_the_registry_settings_link_and_publish_tag(): void
    {
        $registry = app(MasterDataRegistry::class);

        $this->assertInstanceOf(RotationMirror::class, $registry->mirror('rotations'));
        $this->assertSame('rotations', $registry->entityForEvent('rotation.batch_updated'));
        $this->assertSame('sso-master-data-rotations', $registry->mirror('rotations')->publishTag());
        $this->assertTrue($registry->mirror('rotations')->isInstalled());
        $this->assertSame('https://sso.test/system/rotations', SettingEntity::Rotations->settingsUrl());
    }
}
