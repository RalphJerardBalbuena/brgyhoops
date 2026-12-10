<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks players approved through a replacement window (S4.8), so
     * replacements can be limited to the number of admin-rejected players.
     * Existing rows default to false.
     */
    public function up(): void
    {
        Schema::table('player_team', function (Blueprint $table) {
            $table->boolean('is_replacement')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('player_team', function (Blueprint $table) {
            $table->dropColumn('is_replacement');
        });
    }
};
