<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow a manager to apply to the same tournament again after a
     * rejection, keeping the rejected application as history.
     *
     * The unique (tournament_id, user_id) index allowed only one application
     * ever. It is replaced by a plain index; "at most one pending or approved
     * application per manager and tournament" is enforced in
     * App\Support\TournamentApplications, which serializes submissions per
     * manager with a row lock. No rows are changed or removed.
     */
    public function up(): void
    {
        Schema::table('tournament_applications', function (Blueprint $table) {
            // Add the replacement first: InnoDB may be using the unique index
            // for the tournament_id foreign key.
            $table->index(['tournament_id', 'user_id'], 'tournament_applications_tournament_user_index');
        });

        Schema::table('tournament_applications', function (Blueprint $table) {
            $table->dropUnique(['tournament_id', 'user_id']);
        });
    }

    public function down(): void
    {
        // Restoring the unique index would require deleting reapplication
        // history, so refuse instead of losing data.
        $duplicates = DB::table('tournament_applications')
            ->select('tournament_id', 'user_id')
            ->groupBy('tournament_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicates) {
            throw new RuntimeException(
                'Cannot restore the one-application-per-tournament index: some managers have reapplied. '
                . 'Restore from a backup instead.'
            );
        }

        Schema::table('tournament_applications', function (Blueprint $table) {
            $table->unique(['tournament_id', 'user_id']);
        });

        Schema::table('tournament_applications', function (Blueprint $table) {
            $table->dropIndex('tournament_applications_tournament_user_index');
        });
    }
};
