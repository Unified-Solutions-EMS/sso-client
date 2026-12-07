<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\Rotations\RotationChildTable;

/**
 * Lets a mirrored rotation block carry no time (UNI-2452): a rotation is
 * only the days a pattern works, and the shift times belong to the app
 * (Crew Scheduling's templates). `start_time` and `duration_minutes` become
 * nullable and `span_days` (1..4, the calendar days one turn covers) is
 * added. Loosening only: no row is rewritten, and blocks that already have
 * times keep them. An app without the rotations mirror has no blocks table
 * and nothing happens. Published by
 * `vendor:publish --tag=sso-master-data-rotations`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = RotationChildTable::BLOCKS;

        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            // release-check: allow change-column - same type and length, only made nullable; every write the stable release makes still fits
            $blueprint->string('start_time', 5)->nullable()->change();
            // release-check: allow change-column - same type, only made nullable; every write the stable release makes still fits
            $blueprint->unsignedSmallInteger('duration_minutes')->nullable()->change();
        });

        if (! Schema::hasColumn($table, 'span_days')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unsignedTinyInteger('span_days')->nullable();
            });
        }
    }

    /**
     * Drops `span_days`. The times stay nullable: blocks stored without a
     * time would not fit NOT NULL again, and a resync refills them.
     */
    public function down(): void
    {
        $table = RotationChildTable::BLOCKS;

        if (Schema::hasTable($table) && Schema::hasColumn($table, 'span_days')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('span_days');
            });
        }
    }
};
