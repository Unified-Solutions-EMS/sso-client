<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Usage;

use Unified\SsoClient\Tests\Feature\MasterData\Vehicles\VehiclesTestCase;

/**
 * CloudPCR's dem_vehicles soft-deletes: a deleted row is not held, and a
 * switched-on list whose mirror migration has not run cannot answer.
 */
class ListUsageCloudPcrShapeTest extends VehiclesTestCase
{
    protected string $shape = 'cloudpcr';

    public function test_a_soft_deleted_row_is_not_held(): void
    {
        $company = $this->company(10);
        $this->localVehicle($company, 'Medic 1', ['sso_vehicle_id' => 501, 'is_active' => true]);
        $this->localVehicle($company, 'Medic 2', ['sso_vehicle_id' => 502, 'is_active' => true, 'deleted_at' => now()]);

        $this->withToken('core-key')->postJson('/api/internal/master-data/usage', ['sso_company_id' => 10, 'entity' => 'vehicles', 'ids' => [501, 502]])
            ->assertOk()
            ->assertExactJson([
                'app_slug' => 'cloudpcr',
                'entity' => 'vehicles',
                'keeps_list' => true,
                'provisioned' => true,
                'used' => [['id' => 501, 'detail' => null]],
            ]);
    }
}
