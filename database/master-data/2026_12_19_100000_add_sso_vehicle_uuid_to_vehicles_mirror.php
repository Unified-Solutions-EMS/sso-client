<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\MasterDataRegistry;
use Unified\SsoClient\MasterData\Vehicles\VehicleMirror;

/**
 * Adds `sso_vehicle_uuid` (SSO's uuid for the linked vehicle) to the app's
 * vehicles mirror table, with a plain (company_id, sso_vehicle_uuid) index.
 * A vehicle is identified by that uuid, never by its VIN (DEV-533). The
 * table comes from the bound VehicleProjection (Fleet's and CAD's
 * `vehicles`, CloudPCR's `dem_vehicles`); an app whose table is missing or
 * not a mirror yet is left alone. Published with `sso-master-data-vehicles`.
 *
 * The column is nullable and added without AFTER, so MySQL 8 adds it in
 * place without copying the table; the mirror fills it on the next resync
 * or delivery. The index is not unique: nothing here can prove an app's
 * existing rows never will share one. Nothing here deletes or rewrites a
 * row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = $this->mirrorTable();

        if ($table === null) {
            return;
        }

        if (! Schema::hasColumn($table, VehicleMirror::SSO_UUID_COLUMN)) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->uuid(VehicleMirror::SSO_UUID_COLUMN)->nullable();
            });
        }

        if (! Schema::hasIndex($table, $this->indexName($table))) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->index(['company_id', VehicleMirror::SSO_UUID_COLUMN], $this->indexName($table));
            });
        }
    }

    public function down(): void
    {
        $table = $this->mirrorTable();

        if ($table === null) {
            return;
        }

        if (Schema::hasIndex($table, $this->indexName($table))) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropIndex($this->indexName($table));
            });
        }

        if (Schema::hasColumn($table, VehicleMirror::SSO_UUID_COLUMN)) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn(VehicleMirror::SSO_UUID_COLUMN);
            });
        }
    }

    private function mirrorTable(): ?string
    {
        $mirror = app(MasterDataRegistry::class)->mirror('vehicles');

        assert($mirror instanceof VehicleMirror);

        $table = $mirror->table();

        return Schema::hasTable($table) && Schema::hasColumn($table, VehicleMirror::SSO_ID_COLUMN) ? $table : null;
    }

    private function indexName(string $table): string
    {
        return "{$table}_company_sso_vehicle_uuid_index";
    }
};
