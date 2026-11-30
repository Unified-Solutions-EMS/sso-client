<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->string('nickname')->nullable();
            $table->boolean('is_spare')->default(false);
            $table->timestamp('checked_at')->useCurrent();
            $table->softDeletes();
            $table->timestamps();
            $table->foreignId('station_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_ref')->nullable()->unique();
            $table->index(['company_id', 'nickname']);
            $table->dropIndex('trucks_old_index');
            $table->dropForeign(['old_id']);
        });

        DB::statement('UPDATE trucks SET is_spare = 0 WHERE is_spare IS NULL');
    }

    public function down(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->dropColumn(['nickname', 'is_spare', 'checked_at']);
        });
    }
};
