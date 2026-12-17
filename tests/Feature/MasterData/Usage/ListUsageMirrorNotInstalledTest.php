<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Usage;

use Unified\SsoClient\Contracts\ListUsageProvider;
use Unified\SsoClient\Tests\Feature\MasterData\Vehicles\VehiclesTestCase;

class ListUsageMirrorNotInstalledTest extends VehiclesTestCase
{
    protected string $shape = 'fleet';

    protected bool $runMirrorMigration = false;

    public function test_a_switched_on_list_without_its_mirror_cannot_answer(): void
    {
        $this->company(10);
        $this->mock(ListUsageProvider::class)->shouldNotReceive('usage');

        $this->withToken('core-key')->postJson('/api/internal/master-data/usage', ['sso_company_id' => 10, 'entity' => 'vehicles', 'ids' => [501]])
            ->assertStatus(503)
            ->assertJson(['app_slug' => 'fleet-management', 'entity' => 'vehicles']);
    }
}
