<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\Facilities\FacilityMirror;
use Unified\SsoClient\MasterData\MasterDataRegistry;

/**
 * Adds `sso_display_name` (SSO's "Name crews see", null when the agency gave
 * none) to the app's facility mirror table. The table comes from the bound
 * FacilityProjection (`facilities`, CloudPCR's `dem_facility_entries`); an
 * app whose table is missing or not a mirror yet is left alone. A table that
 * keeps the list a facility came from (`registry_state`) also gets
 * `state_codes` when it has none, because FacilityCrewName needs each
 * state's name for a facility without a name of the agency's own.
 *
 * Published with `sso-master-data-facilities`, or on its own with
 * `sso-master-data-facility-display-name` by an app that already has the
 * mirror. Both columns are nullable; FacilityMirror fills them on the next
 * delivery or resync. Nothing here deletes or rewrites a row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = $this->mirrorTable();

        if ($table === null) {
            return;
        }

        if (! Schema::hasColumn($table, FacilityMirror::DISPLAY_NAME_COLUMN)) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->string(FacilityMirror::DISPLAY_NAME_COLUMN, 100)->nullable();
            });
        }

        if (Schema::hasColumn($table, 'registry_state') && ! Schema::hasColumn($table, 'state_codes')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->text('state_codes')->nullable();
            });
        }
    }

    /**
     * `state_codes` stays: an app may have had its own (CloudPCR does).
     */
    public function down(): void
    {
        $table = $this->mirrorTable();

        if ($table !== null && Schema::hasColumn($table, FacilityMirror::DISPLAY_NAME_COLUMN)) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn(FacilityMirror::DISPLAY_NAME_COLUMN);
            });
        }
    }

    private function mirrorTable(): ?string
    {
        $mirror = app(MasterDataRegistry::class)->mirror('facilities');

        assert($mirror instanceof FacilityMirror);

        $table = $mirror->table();

        return Schema::hasTable($table) && Schema::hasColumn($table, FacilityMirror::SSO_ID_COLUMN) ? $table : null;
    }
};
