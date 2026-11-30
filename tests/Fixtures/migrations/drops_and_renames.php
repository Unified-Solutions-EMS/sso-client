<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('old_checks');
        Schema::drop('older_checks');
        Schema::rename('trucks', 'vehicles');

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('mileage');
            $table->renameColumn('vin', 'vehicle_vin');
            $table->dropSoftDeletes();
        });

        Schema::connection('mysql')->dropColumns('checks', ['notes']);
    }
};
