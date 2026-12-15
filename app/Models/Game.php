<?php

namespace App\Models;

use App\Support\Brackets;
use App\Support\GoogleMaps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class Game extends Model
{
    /** live = in progress: its running score shows, but only completed games count in standings. */
    public const STATUSES = ['scheduled', 'live', 'completed', 'cancelled'];

    protected $fillable = [
        'tournament_id',
        'home_team_id',
        'away_team_id',
        'scheduled_at',
        'home_score',
        'away_score',
        'venue',
        'latitude',
        'longitude',
        'status',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    protected static function booted(): void
    {
        // S4.9: link games to their bracket fixture and advance winners.
        static::saved(fn (Game $game) => Brackets::gameSaved($game));
        static::deleted(fn (Game $game) => Brackets::gameDeleted($game));
    }

    public function bracketMatch(): BelongsTo
    {
        return $this->belongsTo(BracketMatch::class);
    }

    /**
     * Whether the games.latitude/longitude columns exist (their migration has run).
     */
    public static function supportsCoordinates(): bool
    {
        return Schema::hasColumn('games', 'latitude')
            && Schema::hasColumn('games', 'longitude');
    }

    /**
     * Whether the game has a valid exact map pin.
     */
    public function hasCoordinates(): bool
    {
        return GoogleMaps::validCoordinates($this->latitude, $this->longitude);
    }

    /**
     * Google Maps directions link to the exact pin, or null without one.
     */
    public function coordinateDirectionsUrl(): ?string
    {
        return GoogleMaps::coordinateDirectionsUrl($this->latitude, $this->longitude);
    }

    /**
     * The next scheduled, future games involving any of the given teams in
     * a tournament (manager dashboard and player My Tournaments).
     *
     * @param  iterable<int>  $teamIds
     * @return Collection<int, self>
     */
    public static function upcomingForTeams(int $tournamentId, iterable $teamIds, int $limit = 3): Collection
    {
        $teamIds = collect($teamIds)->filter()->values();

        if ($teamIds->isEmpty()) {
            return collect();
        }

        return self::query()
            ->where('tournament_id', $tournamentId)
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>=', now())
            ->where(fn ($query) => $query->whereIn('home_team_id', $teamIds)->orWhereIn('away_team_id', $teamIds))
            ->with(['homeTeam', 'awayTeam'])
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Directions to the exact pin, else to the venue text, else (no venue) to
     * the tournament's venue pin or name; null without any.
     */
    public function directionsUrl(): ?string
    {
        // A game without its own venue or pin is played at the tournament venue.
        return GoogleMaps::directionsUrl($this->venue, $this->latitude, $this->longitude)
            ?? (GoogleMaps::usableVenue($this->venue) === null ? $this->tournament?->venueDirectionsUrl() : null);
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }
}
