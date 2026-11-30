<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            if (! Schema::hasColumn('qualifications', 'sso_qualification_id')) {
                $table->unsignedBigInteger('sso_qualification_id')->nullable();
            }
            $table->string('code')->default('');
        });

        Schema::table('qualifications', function (Blueprint $table): void {
            $table->unique(['company_id', 'sso_qualification_id'], 'qualifications_company_sso_unique');
            $table->unique(['company_id', 'code']);
            $table->foreign('sso_qualification_id')->references('id')->on('sso_qualifications');
        });
    }
};
