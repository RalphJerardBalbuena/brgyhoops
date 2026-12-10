<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Team extends Model
{
    protected $fillable = [
        'tournament_id',
        'user_id',
        'name',
        'short_name',
        'description',
    ];

    /**
     * eliminated_at is set only by the admin elimination action (not fillable).
     */
    protected $casts = [
        'eliminated_at' => 'datetime',
        'replacement_deadline' => 'datetime',
        'applied_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    /**
     * Proof file of the payment row the database cascade removes with this
     * team; set while deleting, not a column.
     */
    public ?string $proofPathToClean = null;

    protected static function booted(): void
    {
        // Remove the private proof file too, once the deletion has committed.
        static::deleting(function (Team $team) {
            if (Tournament::supportsEntryFee()) {
                $team->proofPathToClean = TeamPayment::where('team_id', $team->id)->value('proof_path');
            }
        });

        static::deleted(function (Team $team) {
            if ($path = $team->proofPathToClean) {
                \Illuminate\Support\Facades\DB::afterCommit(
                    fn () => \App\Support\TeamPayments::deleteIfUnreferenced($path)
                );
            }
        });
    }

    /**
     * Whether the player review / replacement deadline columns exist (S4.7, S4.8).
     */
    public static function supportsPlayerReview(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('player_team', 'rejection_reason')
            && \Illuminate\Support\Facades\Schema::hasColumn('player_team', 'is_replacement')
            && \Illuminate\Support\Facades\Schema::hasColumn('teams', 'replacement_deadline');
    }

    /**
     * Every submitted player (any status) with the admin review fields,
     * for the admin review screen and the manager's own team views.
     */
    public function submittedPlayers(): BelongsToMany
    {
        return $this->players()->withPivot(['rejection_reason', 'rejected_at', 'rejected_by']);
    }

    /**
     * Whether an admin officially eliminated the team from its tournament.
     */
    public function isEliminated(): bool
    {
        return $this->eliminated_at !== null;
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'player_team',
            'team_id',
            'player_id'
        )->withPivot('status')->withTimestamps();
    }

    /**
     * Players on the team's roster (approved join requests).
     */
    public function roster(): BelongsToMany
    {
        return $this->players()->wherePivot('status', 'approved');
    }

    /**
     * The team's entry fee proof of payment (S4.3), if submitted.
     */
    public function payment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TeamPayment::class);
    }

    public function homeGames(): HasMany
    {
        return $this->hasMany(Game::class, 'home_team_id');
    }

    public function awayGames(): HasMany
    {
        return $this->hasMany(Game::class, 'away_team_id');
    }
}