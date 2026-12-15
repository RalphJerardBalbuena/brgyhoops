<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin corrections to a team's standing (added on top of game results).
        Schema::create('standing_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('wins')->default(0);
            $table->integer('losses')->default(0);
            $table->integer('points')->default(0);
            $table->string('reason', 500);
            $table->timestamps();

            $table->index(['tournament_id', 'team_id']);
        });

        // Who changed a game's score or status, and from what to what.
        Schema::create('game_score_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('old_home_score')->nullable();
            $table->unsignedInteger('old_away_score')->nullable();
            $table->string('old_status')->nullable();
            $table->unsignedInteger('new_home_score')->nullable();
            $table->unsignedInteger('new_away_score')->nullable();
            $table->string('new_status');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_score_logs');
        Schema::dropIfExists('standing_adjustments');
    }
};
