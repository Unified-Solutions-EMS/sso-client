<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Usage;

use Unified\SsoClient\Contracts\ListUsageProvider;
use Unified\SsoClient\Tests\Feature\MasterData\Vehicles\VehiclesTestCase;

/**
 * CloudPCR's dem_vehicles soft-deletes: a deleted row is never asked about.
 */
class ListUsageCloudPcrShapeTest extends VehiclesTestCase
{
    protected string $shape = 'cloudpcr';

    public function test_a_soft_deleted_row_is_never_counted(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => true, 'deleted_at' => now()]);

        $this->app->instance(ListUsageProvider::class, new class implements ListUsageProvider
        {
            public function usage(string $entity, int $localCompanyId, array $localIds): ?array
            {
                return array_map(fn (): string => '1 chart', $localIds);
            }
        });

        $this->withToken('core-key')->postJson('/api/internal/master-data/usage', ['sso_company_id' => 10, 'entity' => 'vehicles', 'ids' => [501, 502]])
            ->assertOk()
            ->assertExactJson([
                'app_slug' => 'cloudpcr',
                'entity' => 'vehicles',
                'keeps_list' => true,
                'answers' => true,
                'provisioned' => true,
                'used' => [['id' => 501, 'detail' => '1 chart']],
            ]);
    }
}
