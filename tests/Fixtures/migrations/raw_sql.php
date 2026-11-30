<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE trucks MODIFY vin VARCHAR(17) NOT NULL');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trucks_audit;
        SQL);
        DB::connection('mysql')->statement('truncate table check_cache');
        DB::statement($this->sql);
        DB::statement('CREATE INDEX trucks_name ON trucks (name)');
    }
};
