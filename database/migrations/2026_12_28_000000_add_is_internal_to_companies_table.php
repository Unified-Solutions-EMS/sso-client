<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an agency is one of Unified's own (demo, test, Unified Billing).
 * SSO owns the switch; the sign-in sync and company events keep this copy
 * current. Unified team accounts are left out of an agency's lists of people
 * except inside these agencies (DEV-899). Purely additive with a default, so
 * an older release running against the same database keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('companies') || Schema::hasColumn('companies', 'is_internal')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('is_internal')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('companies') || ! Schema::hasColumn('companies', 'is_internal')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('is_internal');
        });
    }
};
