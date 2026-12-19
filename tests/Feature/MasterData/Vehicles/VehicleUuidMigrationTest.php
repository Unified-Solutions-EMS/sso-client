<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Vehicles;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The DEV-533 migration adds `sso_vehicle_uuid` and a plain
 * (company_id, sso_vehicle_uuid) index to the table the bound projection
 * names (CloudPCR's `dem_vehicles` here), leaves an app without the mirror
 * alone, reruns cleanly, and an app that has not run it keeps mirroring.
 */
class VehicleUuidMigrationTest extends VehiclesTestCase
{
    protected string $shape = 'cloudpcr';

    protected bool $runMirrorMigration = false;

    private function migration(): object
    {
        return require __DIR__.'/../../../../database/master-data/2026_12_19_100000_add_sso_vehicle_uuid_to_vehicles_mirror.php';
    }

    public function test_it_does_nothing_until_the_table_is_a_mirror(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('dem_vehicles', 'sso_vehicle_uuid'));
        $this->assertFalse(Schema::hasTable('vehicles'));
    }

    public function test_it_adds_the_column_and_index_through_the_bound_projection_and_reruns_cleanly(): void
    {
        $vehicle = $this->localVehicle($this->company(70), 'M-1', ['uuid' => '00000000-0000-4000-8000-000000000001']);

        (require __DIR__.'/../../../../database/master-data/2026_10_11_000000_create_or_extend_vehicles_mirror.php')->up();
        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('dem_vehicles', 'sso_vehicle_uuid'));
        $this->assertTrue(Schema::hasIndex('dem_vehicles', 'dem_vehicles_company_sso_vehicle_uuid_index'));
        $this->assertFalse(Schema::hasIndex('dem_vehicles', ['company_id', 'sso_vehicle_uuid'], 'unique'));
        $this->assertNull(DB::table('dem_vehicles')->find($vehicle)->sso_vehicle_uuid, 'existing rows are not rewritten');

        $this->migration()->down();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('dem_vehicles', 'sso_vehicle_uuid'));
        $this->assertTrue(Schema::hasColumn('dem_vehicles', 'sso_vehicle_id'));
        $this->assertSame(1, DB::table('dem_vehicles')->count());
    }

    public function test_an_app_that_has_not_run_it_keeps_mirroring_without_the_uuid(): void
    {
        $companyId = $this->company(70);
        $local = $this->localVehicle($companyId, 'M 1', ['dvehicle_02' => 'TESTVIN0000000001']);
        $this->runOlderMirrorMigrations();

        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(901, 'M-1', ['vin' => 'TESTVIN0000000002']))
            ->assertJson(['result' => 'created']);
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(902, 'M-1'))
            ->assertJson(['result' => 'linked']);

        $this->assertSame(902, (int) DB::table('dem_vehicles')->find($local)->sso_vehicle_id);
        $this->assertNotNull($this->mirrored($companyId, 901));
        $this->assertFalse(Schema::hasColumn('dem_vehicles', 'sso_vehicle_uuid'));
    }

    private function runOlderMirrorMigrations(): void
    {
        (require __DIR__.'/../../../../database/master-data/2026_10_11_000000_create_or_extend_vehicles_mirror.php')->up();
        (require __DIR__.'/../../../../database/master-data/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php')->up();
    }
}
