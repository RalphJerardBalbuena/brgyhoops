<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One fixture in a saved bracket (S4.9).
 *
 * A bye (is_bye) has a single team that advances without a game, so it is
 * never a Game and never counts in standings. Knockout winners advance to
 * next_match_id in next_slot ("home" or "away").
 */
class BracketMatch extends Model
{
    protected $fillable = [];

    protected $casts = [
        'is_bye' => 'boolean',
    ];

    public function bracket(): BelongsTo
    {
        return $this->belongsTo(Bracket::class);
    }

    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'winner_team_id');
    }

    public function nextMatch(): BelongsTo
    {
        return $this->belongsTo(BracketMatch::class, 'next_match_id');
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class)->orderBy('scheduled_at');
    }

    /**
     * Display name for a slot: the team, else its placeholder, else "TBD".
     */
    public function slotName(string $slot): string
    {
        $team = $slot === 'home' ? $this->homeTeam : $this->awayTeam;
        $placeholder = $slot === 'home' ? $this->home_placeholder : $this->away_placeholder;

        if ($team) {
            return $team->name;
        }

        if ($this->is_bye) {
            return 'Bye';
        }

        return $placeholder ?: 'TBD';
    }
}
