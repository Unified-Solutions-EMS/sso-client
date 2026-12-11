<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The person's own choices about which texts they get, synced from SSO
 * (`Unified\SsoClient\Texts\TextKind`, `Concerns\ReceivesTexts`). Only the
 * choices the person made are stored; a missing key means the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'text_preferences')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->json('text_preferences')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'text_preferences')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('text_preferences');
        });
    }
};
