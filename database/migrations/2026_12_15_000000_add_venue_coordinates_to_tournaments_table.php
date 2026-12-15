<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Exact map pin for the tournament's primary venue (the court), so
     * directions go to the court instead of a barangay name.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->decimal('venue_lat', 10, 7)->nullable()->after('venue');
            $table->decimal('venue_lng', 10, 7)->nullable()->after('venue_lat');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['venue_lat', 'venue_lng']);
        });
    }
};
