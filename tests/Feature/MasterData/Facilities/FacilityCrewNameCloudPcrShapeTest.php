<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Facilities;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\Facilities\FacilityCrewName;

/**
 * The mirror writes `sso_display_name` beside CloudPCR's own projection,
 * which does not know the column.
 */
class FacilityCrewNameCloudPcrShapeTest extends FacilitiesTestCase
{
    public function test_the_name_lands_on_the_entry_without_a_projection_change(): void
    {
        (require __DIR__.'/../../../../database/master-data/2026_12_27_110000_add_sso_display_name_to_facilities_mirror.php')->up();
        $this->assertFalse(Schema::hasColumn('dem_facility_entries', 'state_codes'), 'Only a table that keeps registry_state gets it.');
        $this->company(70);

        $this->deliver('facility.created', 70, $this->facilityRecord(601, 'Example Regional', ['display_name' => 'Regional ER']))
            ->assertJson(['result' => 'created']);

        $entry = $this->mirrored(601);
        $this->assertSame('Example Regional', $entry->dfacility_02);
        $this->assertSame('Regional ER', FacilityCrewName::forRow($entry, null, FacilityCrewName::DEM_COLUMNS));

        DB::table('dem_facility_entries')->update(['sso_display_name' => null]);
        $this->assertSame('Example Regional', FacilityCrewName::forRow($this->mirrored(601), null, FacilityCrewName::DEM_COLUMNS));
    }
}
