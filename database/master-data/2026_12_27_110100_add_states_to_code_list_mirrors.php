<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\CodeLists\CodeListMirror;
use Unified\SsoClient\MasterData\Medications\MedicationMirror;
use Unified\SsoClient\MasterData\Procedures\ProcedureMirror;

/**
 * Adds `states` (each reporting state's own levels, SSO DEV-835) to the
 * medications and procedures mirror tables; a table the app does not have is
 * skipped. Null means the row has one set of levels, which is every row of
 * an agency that reports to one state. JSON text, like the other lists.
 *
 * Published with `sso-master-data-medications` and `-procedures`, or on its
 * own with `sso-master-data-code-list-states` by an app that already has the
 * tables. CodeListMirror fills it on the next delivery or resync.
 */
return new class extends Migration
{
    private const TABLES = [MedicationMirror::TABLE, ProcedureMirror::TABLE];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, CodeListMirror::STATES_COLUMN)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->text(CodeListMirror::STATES_COLUMN)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, CodeListMirror::STATES_COLUMN)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn(CodeListMirror::STATES_COLUMN);
                });
            }
        }
    }
};
