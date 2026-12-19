<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which main-agency row each training-account copy came from (DEV-415), so a
 * second `training.clone` skips what it already copied and a copied child
 * finds its copied parent. A new table, so nothing older reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sso_training_clone_rows')) {
            return;
        }

        Schema::create('sso_training_clone_rows', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('training_company_id');
            $table->string('table_name', 128);
            $table->string('source_id', 64);
            $table->string('target_id', 64);
            $table->timestamps();

            $table->unique(['training_company_id', 'table_name', 'source_id'], 'sso_training_clone_rows_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_training_clone_rows');
    }
};
