<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->unique(['company_id', 'unit_number']);
            $table->foreign('station_id')->references('id')->on('stations');
            $table->primary('uuid');
            $table->string('badge')->default('x')->unique();
        });
    }
};
