<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->string('plate');
            $table->foreignId('station_id')->constrained();
            $table->string('color')->nullable(false);
            $table->morphs('owner');
        });
    }
};
