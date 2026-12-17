<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Usage;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Unified\SsoClient\Contracts\ListUsageDetails;
use Unified\SsoClient\Tests\Feature\MasterData\Vehicles\VehiclesTestCase;

/**
 * POST /api/internal/master-data/usage (DEV-451). The standard shape has
 * Crew-style locations and the default vehicles table, both mirrors installed.
 */
class ListUsageEndpointTest extends VehiclesTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sso.master_data.locations', true);
    }

    /**
     * @param  list<int>  $ids
     */
    private function ask(int $ssoCompanyId, string $entity, array $ids, string $key = 'core-key'): TestResponse
    {
        return $this->withToken($key)->postJson('/api/internal/master-data/usage', [
            'sso_company_id' => $ssoCompanyId,
            'entity' => $entity,
            'ids' => $ids,
        ]);
    }

    public function test_the_route_requires_the_core_api_key(): void
    {
        $this->postJson('/api/internal/master-data/usage', ['sso_company_id' => 10, 'entity' => 'vehicles', 'ids' => [1]])->assertUnauthorized();
        $this->ask(10, 'vehicles', [1], 'wrong')->assertUnauthorized();
    }

    public function test_it_names_the_linked_turned_on_vehicles_it_holds(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => false]);
        $this->localVehicle($company, 'Medic 3', ['is_active' => true]);

        $this->ask(10, 'vehicles', [501, 502, 503])
            ->assertOk()
            ->assertExactJson([
                'app_slug' => 'crew-scheduling',
                'entity' => 'vehicles',
                'keeps_list' => true,
                'provisioned' => true,
                'used' => [['id' => 501, 'detail' => null]],
            ]);
    }

    public function test_a_vehicle_it_does_not_hold_is_an_empty_list(): void
    {
        $this->company(10);

        $this->ask(10, 'vehicles', [501])
            ->assertOk()
            ->assertJson(['keeps_list' => true, 'provisioned' => true, 'used' => []]);
    }

    public function test_it_answers_for_locations_too(): void
    {
        $company = $this->company(10);
        DB::table('locations')->insert([
            ['company_id' => $company, 'name' => 'Station 1', 'sso_location_id' => 71, 'is_active' => true],
            ['company_id' => $company, 'name' => 'Station 2', 'sso_location_id' => 72, 'is_active' => false],
        ]);

        $this->ask(10, 'locations', [71, 72])
            ->assertOk()
            ->assertJson(['entity' => 'locations', 'keeps_list' => true, 'used' => [['id' => 71, 'detail' => null]]])
            ->assertJsonCount(1, 'used');
    }

    public function test_another_companys_rows_never_count(): void
    {
        $this->company(10);
        $other = $this->company(20, 'Other');
        $this->localVehicle($other, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        DB::table('locations')->insert(['company_id' => $other, 'name' => 'Station 1', 'sso_location_id' => 71, 'is_active' => true]);

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['provisioned' => true, 'used' => []]);
        $this->ask(10, 'locations', [71])->assertOk()->assertJson(['provisioned' => true, 'used' => []]);
        $this->ask(20, 'vehicles', [501])->assertOk()->assertJson(['used' => [['id' => 501]]]);
    }

    public function test_a_company_this_app_does_not_have_is_a_normal_answer(): void
    {
        $other = $this->company(20, 'Other');
        $this->localVehicle($other, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);

        $this->ask(77, 'vehicles', [501])
            ->assertOk()
            ->assertJson(['keeps_list' => true, 'provisioned' => false, 'used' => []]);
    }

    public function test_an_app_that_does_not_keep_the_list_says_so(): void
    {
        config(['sso.master_data.vehicles' => false]);
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);

        $this->ask(10, 'vehicles', [501])
            ->assertOk()
            ->assertExactJson([
                'app_slug' => 'crew-scheduling',
                'entity' => 'vehicles',
                'keeps_list' => false,
                'provisioned' => true,
                'used' => [],
            ]);
    }

    public function test_a_malformed_request_is_refused(): void
    {
        $this->company(10);

        $this->ask(10, 'facilities', [1])->assertStatus(422);
        $this->ask(10, 'vehicles', [])->assertStatus(422);
        $this->ask(10, 'vehicles', ['abc'])->assertStatus(422);
        $this->ask(10, 'vehicles', range(1, 501))->assertStatus(422);
        $this->withToken('core-key')->postJson('/api/internal/master-data/usage', ['entity' => 'vehicles', 'ids' => [1]])->assertStatus(422);
    }

    public function test_a_bound_provider_adds_a_short_line_for_held_rows_only(): void
    {
        $company = $this->company(10);
        $held = $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => true]);

        $seen = null;
        $this->app->instance(ListUsageDetails::class, new class($seen) implements ListUsageDetails
        {
            public function __construct(public mixed &$seen) {}

            public function details(string $entity, int $localCompanyId, array $localIds): array
            {
                $this->seen = [$entity, $localCompanyId, $localIds];

                return [
                    501 => "  12 service   records\n",
                    502 => str_repeat('x', 300),
                    999 => 'not asked',
                ];
            }
        });

        $response = $this->ask(10, 'vehicles', [501, 502])->assertOk();

        $this->assertSame(['vehicles', $company, [501 => $held, 502 => $held + 1]], $seen);
        $this->assertSame(['id' => 501, 'detail' => '12 service records'], $response->json('used.0'));
        $this->assertSame(120, mb_strlen((string) $response->json('used.1.detail')));
        $this->assertCount(2, $response->json('used'));
    }

    public function test_a_failing_provider_costs_only_its_lines(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->app->instance(ListUsageDetails::class, new class implements ListUsageDetails
        {
            public function details(string $entity, int $localCompanyId, array $localIds): array
            {
                throw new RuntimeException('boom');
            }
        });

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['used' => [['id' => 501, 'detail' => null]]]);
    }
}
