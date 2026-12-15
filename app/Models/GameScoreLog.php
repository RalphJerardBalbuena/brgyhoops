<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail of game score/status changes made by admins.
 */
class GameScoreLog extends Model
{
    protected $fillable = [
        'game_id', 'user_id',
        'old_home_score', 'old_away_score', 'old_status',
        'new_home_score', 'new_away_score', 'new_status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Record a change to the game's score or status (call after saving).
     *
     * @param  array{home_score: ?int, away_score: ?int, status: ?string}  $before
     */
    public static function record(Game $game, array $before, ?User $user): void
    {
        $score = fn ($value) => $value === null || $value === '' ? null : (int) $value;
        $after = ['home_score' => $score($game->home_score), 'away_score' => $score($game->away_score), 'status' => $game->status];
        $before = ['home_score' => $score($before['home_score']), 'away_score' => $score($before['away_score']), 'status' => $before['status']];

        if (! Schema::hasTable('game_score_logs') || $before === $after) {
            return;
        }

        self::create([
            'game_id' => $game->id,
            'user_id' => $user?->id,
            'old_home_score' => $before['home_score'],
            'old_away_score' => $before['away_score'],
            'old_status' => $before['status'],
            'new_home_score' => $after['home_score'],
            'new_away_score' => $after['away_score'],
            'new_status' => $game->status,
        ]);
    }
}
