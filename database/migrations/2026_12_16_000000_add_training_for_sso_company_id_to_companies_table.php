<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SSO id of the main agency a training account is for (DEV-415), or null
 * for every other company. Set by SSO through the sign-in sync and company
 * events. Nullable and additive, so an older release still running against
 * the same database keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('companies') || Schema::hasColumn('companies', 'training_for_sso_company_id')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->string('training_for_sso_company_id', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('companies') || ! Schema::hasColumn('companies', 'training_for_sso_company_id')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropIndex(['training_for_sso_company_id']);
            $table->dropColumn('training_for_sso_company_id');
        });
    }
};
