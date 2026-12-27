<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\Agency\AgencyStates;

/**
 * Creates `sso_agency_states`, the read model of the states an agency
 * reports to with the ID, number, name and own fields each state has for it
 * (DEV-821). Published by
 * `vendor:publish --tag=sso-master-data-agency-states`; AgencyMirror fills
 * it once it exists, so an app that does not publish it is unaffected. Run
 * `sso:resync-master-data agency` after migrating to fill it at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(AgencyStates::TABLE)) {
            return;
        }

        Schema::create(AgencyStates::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('state', 2);
            $table->string('state_name')->nullable();
            $table->boolean('is_home')->default(false);
            $table->string('state_agency_id', 50)->nullable();
            $table->string('agency_number', 50)->nullable();
            $table->string('agency_name')->nullable();
            $table->text('custom_values')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(AgencyStates::TABLE);
    }
};
