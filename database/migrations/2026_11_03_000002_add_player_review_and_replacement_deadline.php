<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Individual player rejection by an admin (S4.7) and one replacement
     * deadline per team (S4.8). Rejected rows are kept as history.
     */
    public function up(): void
    {
        Schema::table('player_team', function (Blueprint $table) {
            $table->text('rejection_reason')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->timestamp('replacement_deadline')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('player_team', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['rejection_reason', 'rejected_at']);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn('replacement_deadline');
        });
    }
};
