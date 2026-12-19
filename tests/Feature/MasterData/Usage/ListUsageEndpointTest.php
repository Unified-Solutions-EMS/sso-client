<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Usage;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Unified\SsoClient\Contracts\ListUsageProvider;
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

    /**
     * @param  Closure(string, int, array<int, int>): (array<int, string>|null)  $usage
     */
    private function provide(Closure $usage): void
    {
        $this->app->instance(ListUsageProvider::class, new class($usage) implements ListUsageProvider
        {
            public function __construct(private readonly Closure $usage) {}

            public function usage(string $entity, int $localCompanyId, array $localIds): ?array
            {
                return ($this->usage)($entity, $localCompanyId, $localIds);
            }
        });
    }

    private function provideEverythingAsUsed(): void
    {
        $this->provide(fn (string $entity, int $companyId, array $localIds): array => array_map(fn (): string => '1 unit', $localIds));
    }

    public function test_the_route_requires_the_core_api_key(): void
    {
        $this->postJson('/api/internal/master-data/usage', ['sso_company_id' => 10, 'entity' => 'vehicles', 'ids' => [1]])->assertUnauthorized();
        $this->ask(10, 'vehicles', [1], 'wrong')->assertUnauthorized();
    }

    public function test_a_copy_nothing_points_at_is_not_use(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => true]);
        $this->provide(fn (): array => [501 => '2 units']);

        $this->ask(10, 'vehicles', [501, 502])
            ->assertOk()
            ->assertExactJson([
                'app_slug' => 'crew-scheduling',
                'entity' => 'vehicles',
                'keeps_list' => true,
                'answers' => true,
                'provisioned' => true,
                'used' => [['id' => 501, 'detail' => '2 units']],
            ]);
    }

    public function test_the_app_is_given_its_own_row_ids_turned_off_ones_included(): void
    {
        $company = $this->company(10);
        $on = $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $off = $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => false]);
        $this->localVehicle($company, 'Medic 3', ['is_active' => true]);
        $seen = null;
        $this->provide(function (string $entity, int $companyId, array $localIds) use (&$seen): array {
            $seen = [$entity, $companyId, $localIds];

            return [];
        });

        $this->ask(10, 'vehicles', [501, 502, 503])->assertOk()->assertJson(['answers' => true, 'used' => []]);

        $this->assertSame(['vehicles', $company, [501 => $on, 502 => $off]], $seen);
    }

    public function test_it_answers_for_locations_too(): void
    {
        $company = $this->company(10);
        DB::table('locations')->insert(['company_id' => $company, 'name' => 'Station 1', 'sso_location_id' => 71, 'is_active' => true]);
        $this->provideEverythingAsUsed();

        $this->ask(10, 'locations', [71])
            ->assertOk()
            ->assertJson(['entity' => 'locations', 'keeps_list' => true, 'used' => [['id' => 71, 'detail' => '1 unit']]]);
    }

    public function test_another_companys_rows_never_reach_the_app(): void
    {
        $this->company(10);
        $other = $this->company(20, 'Other');
        $this->localVehicle($other, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        DB::table('locations')->insert(['company_id' => $other, 'name' => 'Station 1', 'sso_location_id' => 71, 'is_active' => true]);
        $this->provideEverythingAsUsed();

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['provisioned' => true])->assertJsonCount(0, 'used');
        $this->ask(10, 'locations', [71])->assertOk()->assertJson(['provisioned' => true])->assertJsonCount(0, 'used');
        $this->ask(20, 'vehicles', [501])->assertOk()->assertJson(['used' => [['id' => 501]]]);
    }

    public function test_a_company_this_app_does_not_have_is_a_normal_answer(): void
    {
        $this->provideEverythingAsUsed();

        $this->ask(77, 'vehicles', [501])
            ->assertOk()
            ->assertJson(['keeps_list' => true, 'provisioned' => false])
            ->assertJsonCount(0, 'used');
    }

    public function test_an_app_that_does_not_keep_the_list_says_so(): void
    {
        config(['sso.master_data.vehicles' => false]);
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->provideEverythingAsUsed();

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['keeps_list' => false])->assertJsonCount(0, 'used');
    }

    public function test_an_app_that_cannot_tell_says_so(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['keeps_list' => true, 'answers' => false])->assertJsonCount(0, 'used');

        $this->provide(fn (): ?array => null);

        $this->ask(10, 'vehicles', [501])->assertOk()->assertJson(['keeps_list' => true, 'answers' => false])->assertJsonCount(0, 'used');
    }

    public function test_a_failure_to_count_is_never_a_no(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->provide(fn (): array => throw new RuntimeException('boom'));

        $this->ask(10, 'vehicles', [501])->assertStatus(503)->assertJsonMissingPath('used')->assertDontSee('boom');
    }

    public function test_lines_are_trimmed_and_cut_and_rows_not_asked_about_are_dropped(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 3', ['sso_vehicle_id' => 503, 'is_active' => true]);
        $this->provide(fn (): array => [501 => "  12 service   requests\n", 502 => str_repeat('x', 300), 503 => ' ', 999 => 'not asked']);

        $response = $this->ask(10, 'vehicles', [501, 502, 503])->assertOk()->assertJsonCount(2, 'used');

        $this->assertSame(['id' => 501, 'detail' => '12 service requests'], $response->json('used.0'));
        $this->assertSame(120, mb_strlen((string) $response->json('used.1.detail')));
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
}
