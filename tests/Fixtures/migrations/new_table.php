<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widgets', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unique(['company_id', 'name']);
            $table->timestamps();
        });

        Schema::table('widgets', function (Blueprint $table) {
            $table->string('code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('widgets');
    }
};
