<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'birthdate',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'birthdate',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'birthdate' => 'date',
        ];
    }

    /**
     * Whether the users.birthdate column exists (its migration has run).
     */
    public static function supportsBirthdate(): bool
    {
        return Schema::hasColumn('users', 'birthdate');
    }

    /**
     * Age in whole years on the given date. Requires a birthdate.
     */
    public function ageOn(CarbonInterface $date): int
    {
        return (int) $this->birthdate->diffInYears($date);
    }

    public function tournaments(): BelongsToMany
    {
        return $this->belongsToMany(Tournament::class);
    }

    /**
     * Tournaments this user may select for active management.
     *
     * Admins may manage any upcoming or ongoing tournament; team managers
     * only those they are assigned to. Completed tournaments (by date) are excluded.
     */
    public function manageableTournaments()
    {
        $query = $this->role === 'admin'
            ? Tournament::query()
            : $this->tournaments();

        return $query->manageable();
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    /**
     * This manager's applications to take part in tournaments.
     *
     * Applications never grant access themselves; see manageableTournaments().
     */
    public function tournamentApplications(): HasMany
    {
        return $this->hasMany(TournamentApplication::class);
    }

    public function joinedTeams(): BelongsToMany
    {
        return $this->belongsToMany(
            Team::class,
            'player_team',
            'player_id',
            'team_id'
        )->withPivot('status')->withTimestamps();
    }
}