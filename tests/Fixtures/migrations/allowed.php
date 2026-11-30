<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            // release-check: allow drop-column - stable stopped reading legacy_notes in release 2026.11.02
            $table->dropColumn('legacy_notes');

            // release-check: allow drop-column - wrong rule named, so this must still fail
            $table->renameColumn('a', 'b');

            // release-check: allow rename-column
            $table->renameColumn('c', 'd');
        });
    }

    public function down(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->dropColumn('down_only');
        });
    }
};
