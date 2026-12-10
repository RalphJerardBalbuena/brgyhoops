<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Saved, server-generated brackets and fixtures (S4.9).
     *
     * One bracket per tournament (unique), so a refresh or a double submit
     * can never reshuffle or duplicate it. Byes are bracket rows only, never
     * games, so they do not affect standings. Games link to their fixture
     * through games.bracket_match_id (several games for a best-of-3 final).
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            // Combination format: groups and qualifiers per group.
            $table->unsignedTinyInteger('group_count')->nullable()->after('finals_format');
            $table->unsignedTinyInteger('qualifiers_per_group')->nullable()->after('group_count');
        });

        Schema::create('brackets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('format', 32);
            $table->string('finals_format', 32)->nullable();
            $table->unsignedTinyInteger('group_count')->nullable();
            $table->unsignedTinyInteger('qualifiers_per_group')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bracket_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bracket_id')->constrained()->cascadeOnDelete();

            // round_robin | group | knockout
            $table->string('stage', 16);
            $table->unsignedTinyInteger('group_number')->nullable();
            $table->unsignedSmallInteger('round');
            $table->unsignedSmallInteger('position');
            $table->unsignedSmallInteger('game_number')->nullable();
            $table->string('label', 64);

            $table->foreignId('home_team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->foreignId('away_team_id')->nullable()->constrained('teams')->nullOnDelete();
            // Where a knockout slot's team comes from before it is known, e.g. "Group A #1".
            $table->string('home_placeholder', 64)->nullable();
            $table->string('away_placeholder', 64)->nullable();

            $table->boolean('is_bye')->default(false);
            $table->foreignId('winner_team_id')->nullable()->constrained('teams')->nullOnDelete();

            $table->foreignId('next_match_id')->nullable()->constrained('bracket_matches')->nullOnDelete();
            $table->string('next_slot', 4)->nullable();

            $table->timestamps();

            $table->unique(['bracket_id', 'stage', 'group_number', 'round', 'position'], 'bracket_matches_slot_unique');
        });

        Schema::table('games', function (Blueprint $table) {
            $table->foreignId('bracket_match_id')->nullable()->constrained('bracket_matches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bracket_match_id');
        });

        Schema::dropIfExists('bracket_matches');
        Schema::dropIfExists('brackets');

        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['group_count', 'qualifiers_per_group']);
        });
    }
};
