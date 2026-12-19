<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Vehicles;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * DEV-533: a vehicle is identified by SSO's uuid, never by its VIN. Not
 * every agency enters VINs and two vehicles can carry the same one by
 * mistake, so the VIN only vetoes a unit number or call sign adoption. SSO's
 * uuid is kept in `sso_vehicle_uuid` on every path that writes the row, and
 * an unlinked row that holds it is adopted before anything else.
 */
class VehicleIdentityTest extends VehiclesTestCase
{
    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyId = $this->company(70);
    }

    public function test_two_local_vehicles_with_the_same_vin_are_each_adopted_by_their_own_sso_vehicle(): void
    {
        $medic1 = $this->localVehicle($this->companyId, 'M-1', ['vin' => 'TESTVIN0000000001']);
        $medic2 = $this->localVehicle($this->companyId, 'M-2', ['vin' => 'TESTVIN0000000001']);

        Http::fake(['sso.test/*' => Http::response($this->snapshot(70, [
            $this->vehicleRecord(902, 'M-2', ['vin' => 'TESTVIN0000000001']),
            $this->vehicleRecord(901, 'M-1', ['vin' => 'TESTVIN0000000001']),
        ]))]);

        $this->artisan('sso:resync-master-data', ['entity' => 'vehicles'])->assertSuccessful();

        $this->assertSame(
            [[901, $this->uuid(901)], [902, $this->uuid(902)]],
            [$this->link($medic1), $this->link($medic2)],
        );
        $this->assertSame(2, DB::table('vehicles')->count());
    }

    public function test_a_vehicle_with_no_vin_is_adopted_by_unit_number(): void
    {
        $local = $this->localVehicle($this->companyId, 'm 1');

        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(901, 'M-1', ['vin' => 'TESTVIN0000000001']))
            ->assertJson(['result' => 'linked']);

        $row = DB::table('vehicles')->find($local);
        $this->assertSame([901, true, 'm 1', $this->uuid(901)], [(int) $row->sso_vehicle_id, (bool) $row->sso_link_pending, $row->unit_number, $row->sso_vehicle_uuid]);
    }

    public function test_a_sso_vehicle_with_the_same_vin_but_another_unit_number_does_not_adopt_by_vin(): void
    {
        $local = $this->localVehicle($this->companyId, 'M-1', ['vin' => 'TESTVIN0000000001']);

        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(902, 'M-2', ['vin' => 'TESTVIN0000000001']))
            ->assertJson(['result' => 'created']);

        $this->assertNull(DB::table('vehicles')->find($local)->sso_vehicle_id);
        $this->assertSame($this->uuid(902), $this->mirrored($this->companyId, 902)->sso_vehicle_uuid);
        $this->assertSame(2, DB::table('vehicles')->count());
    }

    public function test_a_different_vin_still_vetoes_a_unit_number_and_a_call_sign_match(): void
    {
        $replaced = $this->localVehicle($this->companyId, 'M-1', ['vin' => 'TESTVIN0000000009', 'call_sign' => 'MEDIC 1']);

        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(901, 'M-1', ['vin' => 'TESTVIN0000000001', 'call_sign' => 'Medic 1']))
            ->assertJson(['result' => 'created']);

        $this->assertNull(DB::table('vehicles')->find($replaced)->sso_vehicle_id);
    }

    public function test_the_sso_uuid_wins_over_the_unit_number(): void
    {
        $sameUnit = $this->localVehicle($this->companyId, 'M-1');
        $sameUuid = $this->localVehicle($this->companyId, 'Old name', ['sso_vehicle_uuid' => $this->uuid(901), 'vin' => 'TESTVIN0000000009']);

        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(901, 'M-1', ['vin' => 'TESTVIN0000000001']))
            ->assertJson(['result' => 'linked']);

        $this->assertSame(901, (int) DB::table('vehicles')->find($sameUuid)->sso_vehicle_id, 'the uuid is the identity, whatever the VIN says');
        $this->assertNull(DB::table('vehicles')->find($sameUnit)->sso_vehicle_id);
    }

    public function test_the_uuid_is_kept_on_a_webhook_and_follows_sso(): void
    {
        Http::fake();
        $this->deliver('vehicle.created', 70, $this->vehicleRecord(901, 'M-1'))->assertJson(['result' => 'created']);
        $this->assertSame($this->uuid(901), $this->mirrored($this->companyId, 901)->sso_vehicle_uuid);

        $this->deliver('vehicle.updated', 70, $this->vehicleRecord(901, 'M-1', ['uuid' => strtoupper($this->uuid(901))]))
            ->assertJson(['result' => 'unchanged']);
        $this->deliver('vehicle.updated', 70, $this->vehicleRecord(901, 'M-1', ['uuid' => null, 'updated_at' => '2026-10-12T12:00:00+00:00']))
            ->assertJson(['result' => 'updated']);
        $this->assertSame($this->uuid(901), $this->mirrored($this->companyId, 901)->sso_vehicle_uuid, 'a record without a uuid keeps the stored one');
    }

    public function test_the_uuid_is_kept_by_the_import_batch(): void
    {
        Http::fake();

        $this->postWebhook('vehicle.batch_updated', [
            'company' => ['id' => 70, 'division_label' => 'division'],
            'ids' => [901, 902],
            'vehicles' => [$this->vehicleRecord(901, 'M-1'), $this->vehicleRecord(902, 'M-2')],
        ])->assertOk()->assertJson(['status' => 'ok', 'counts' => ['created' => 2]]);

        $this->assertSame($this->uuid(901), $this->mirrored($this->companyId, 901)->sso_vehicle_uuid);
        $this->assertSame($this->uuid(902), $this->mirrored($this->companyId, 902)->sso_vehicle_uuid);
    }

    public function test_a_resync_fills_the_uuid_on_rows_linked_before_it_was_kept(): void
    {
        $linked = $this->localVehicle($this->companyId, 'M-1', ['sso_vehicle_id' => 901, 'is_active' => true, 'sso_updated_at' => '2026-10-11 12:00:00']);

        Http::fake(['sso.test/*' => Http::response($this->snapshot(70, [$this->vehicleRecord(901, 'M-1')]))]);

        $this->artisan('sso:resync-master-data', ['entity' => 'vehicles'])->assertSuccessful();
        $this->assertSame($this->uuid(901), DB::table('vehicles')->find($linked)->sso_vehicle_uuid);

        $this->artisan('sso:resync-master-data', ['entity' => 'vehicles'])
            ->expectsOutputToContain('unchanged=1')
            ->assertSuccessful();
    }

    public function test_the_push_sends_the_stored_uuid(): void
    {
        config(['sso.master_data.vehicles' => false]);
        $kept = $this->localVehicle($this->companyId, 'M-1', ['sso_vehicle_uuid' => $this->uuid(901)]);
        $none = $this->localVehicle($this->companyId, 'M-2');

        Http::fake(['sso.test/api/internal/companies/70/vehicles/import' => Http::response([
            'created' => 1, 'matched' => 1, 'conflicts' => [], 'invalid' => [],
            'mapping' => [(string) $kept => ['sso_id' => 901], (string) $none => ['sso_id' => 902]],
        ])]);

        $this->artisan('sso:push-master-data', ['entity' => 'vehicles'])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request['vehicles'][0]['local_id'] === $kept
            && $request['vehicles'][0]['uuid'] === $this->uuid(901)
            && $request['vehicles'][1]['local_id'] === $none
            && ! array_key_exists('uuid', $request['vehicles'][1]));
    }

    private function uuid(int $ssoId): string
    {
        return $this->vehicleRecord($ssoId, 'X')['uuid'];
    }

    /**
     * @return array{0: int, 1: string|null}
     */
    private function link(int $localId): array
    {
        $row = DB::table('vehicles')->find($localId);

        return [(int) $row->sso_vehicle_id, $row->sso_vehicle_uuid];
    }
}
