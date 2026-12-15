<?php

namespace App\Models;

use App\Support\Barangays;
use App\Support\GoogleMaps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class Tournament extends Model
{
    /**
     * Every tournament lifecycle status.
     */
    public const STATUSES = ['upcoming', 'ongoing', 'completed'];

    /**
     * Statuses that may be selected for active management.
     */
    public const MANAGEABLE_STATUSES = ['upcoming', 'ongoing'];

    /**
     * Display labels for tournament types.
     */
    public const TYPE_LABELS = [
        'inter_zone' => 'Inter-Zone',
        'inter_barangay' => 'Inter-Barangay',
        'inter_town' => 'Inter-Town',
    ];

    /**
     * Basketball tournament formats an admin can choose.
     */
    public const TOURNAMENT_FORMATS = [
        'single_round_robin' => 'Single Round Robin',
        'single_elimination' => 'Single Elimination',
        'combination' => 'Combination Format',
    ];

    /**
     * Finals formats an admin can choose.
     */
    public const FINALS_FORMATS = [
        'single_game' => 'Single Game',
        'best_of_3' => 'Best-of-3',
    ];

    /**
     * Age categories an admin can choose (S4.1). The eligible age range is
     * set per tournament by the admin.
     */
    public const AGE_CATEGORIES = [
        'midget' => 'Midget',
        'junior' => 'Junior',
        'senior' => 'Senior',
    ];

    /**
     * Categories no longer offered but possibly stored on older records.
     * They still display, and an edit may keep them unchanged.
     */
    public const LEGACY_AGE_CATEGORIES = [
        'other' => 'Other',
    ];

    /**
     * Status is derived from the dates; it stays fillable only so legacy
     * records (missing a date) and internal code can still set it.
     */
    protected $fillable = [
        'name',
        'type',
        'venue',
        'venue_lat',
        'venue_lng',
        'prize_pool',
        'tournament_format',
        'finals_format',
        'entry_fee',
        'group_count',
        'qualifiers_per_group',
        'age_category',
        'min_age',
        'max_age',
        'description',
        'rules',
        'start_date',
        'end_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'prize_pool' => 'decimal:2',
        'entry_fee' => 'decimal:2',
        'min_age' => 'integer',
        'max_age' => 'integer',
        'group_count' => 'integer',
        'qualifiers_per_group' => 'integer',
    ];

    protected static function booted(): void
    {
        // Keep the stored column in step with the dates whenever a dated
        // tournament is saved. Undated (legacy) records keep their status.
        static::saving(function (Tournament $tournament) {
            $status = static::statusForDates(
                $tournament->getAttributes()['start_date'] ?? null,
                $tournament->getAttributes()['end_date'] ?? null,
            );

            if ($status !== null) {
                $tournament->setAttribute('status', $status);
            }
        });
    }

    /**
     * Whether the venue pin columns exist (their migration has run).
     */
    public static function supportsVenuePin(): bool
    {
        return Schema::hasColumn('tournaments', 'venue_lat');
    }

    public function hasVenuePin(): bool
    {
        return GoogleMaps::validCoordinates($this->venue_lat ?? null, $this->venue_lng ?? null);
    }

    /**
     * The pin as "lat, lng" for the admin form, or null.
     */
    public function venuePinText(): ?string
    {
        return $this->hasVenuePin()
            ? GoogleMaps::formatCoordinate((float) $this->venue_lat).', '.GoogleMaps::formatCoordinate((float) $this->venue_lng)
            : null;
    }

    /**
     * Directions to the court pin when set, else to the venue name, else null.
     */
    public function venueDirectionsUrl(): ?string
    {
        return GoogleMaps::directionsUrl(Barangays::mapQuery($this->venue), $this->venue_lat ?? null, $this->venue_lng ?? null);
    }

    /**
     * Whether the tournaments.venue column exists (its migration has run).
     */
    public static function supportsVenue(): bool
    {
        return Schema::hasColumn('tournaments', 'venue');
    }

    /**
     * Whether the tournaments.prize_pool column exists (its migration has run).
     */
    public static function supportsPrizePool(): bool
    {
        return Schema::hasColumn('tournaments', 'prize_pool');
    }

    /**
     * The prize pool as pesos (e.g. "₱50,000.00"), or null when not set.
     */
    public function formattedPrizePool(): ?string
    {
        $amount = $this->getAttributes()['prize_pool'] ?? null;

        return $amount === null ? null : '₱'.number_format((float) $amount, 2);
    }

    /**
     * Whether the tournament_format/finals_format columns exist (their migration has run).
     */
    public static function supportsFormats(): bool
    {
        return Schema::hasColumn('tournaments', 'tournament_format')
            && Schema::hasColumn('tournaments', 'finals_format');
    }

    /**
     * Display label for the tournament format, or null when not specified.
     */
    public function tournamentFormatLabel(): ?string
    {
        return self::TOURNAMENT_FORMATS[$this->getAttributes()['tournament_format'] ?? ''] ?? null;
    }

    /**
     * Display label for the finals format, or null when not specified.
     */
    public function finalsFormatLabel(): ?string
    {
        return self::FINALS_FORMATS[$this->getAttributes()['finals_format'] ?? ''] ?? null;
    }

    /**
     * Whether the entry fee column and payments table exist (S4.3 migration has run).
     */
    public static function supportsEntryFee(): bool
    {
        return Schema::hasColumn('tournaments', 'entry_fee') && Schema::hasTable('team_payments');
    }

    /**
     * Whether teams must have a verified payment before approval (fee > ₱0).
     */
    public function requiresPayment(): bool
    {
        return (float) ($this->getAttributes()['entry_fee'] ?? 0) > 0;
    }

    /**
     * The entry fee as pesos, "Free" for ₱0, or null before the migration.
     */
    public function formattedEntryFee(): ?string
    {
        if (! array_key_exists('entry_fee', $this->getAttributes())) {
            return null;
        }

        return $this->requiresPayment()
            ? '₱'.number_format((float) $this->getAttributes()['entry_fee'], 2)
            : 'Free';
    }

    /**
     * Whether the age category/range and rules columns exist (their migration has run).
     */
    public static function supportsEligibility(): bool
    {
        return Schema::hasColumn('tournaments', 'age_category')
            && Schema::hasColumn('tournaments', 'rules');
    }

    /**
     * Display label for the age category, or null when not specified.
     */
    public function ageCategoryLabel(): ?string
    {
        $category = $this->getAttributes()['age_category'] ?? '';

        return self::AGE_CATEGORIES[$category] ?? self::LEGACY_AGE_CATEGORIES[$category] ?? null;
    }

    /**
     * Whether players must meet an age range to take part.
     */
    public function hasAgeLimit(): bool
    {
        return $this->min_age !== null || $this->max_age !== null;
    }

    /**
     * Human-readable age requirement, e.g. "Ages 13–17", or null without a limit.
     */
    public function ageRequirementLabel(): ?string
    {
        return match (true) {
            $this->min_age !== null && $this->max_age !== null => "Ages {$this->min_age}–{$this->max_age}",
            $this->min_age !== null => "Ages {$this->min_age} and up",
            $this->max_age !== null => "Ages {$this->max_age} and under",
            default => null,
        };
    }

    /**
     * Why the player is not age-eligible, or null when eligible.
     *
     * Age is counted on the tournament start date. A player without a
     * birthdate cannot be checked, so they are asked to add one rather than
     * being treated as ineligible by default.
     */
    public function ageEligibilityProblem(User $player): ?string
    {
        if (! $this->hasAgeLimit()) {
            return null;
        }

        if ($player->birthdate === null) {
            return "{$player->name} has no birthdate on file, which this tournament's age requirement ({$this->ageRequirementLabel()}) needs. The player can add it on their profile page.";
        }

        $age = $player->ageOn($this->start_date ?? static::today());

        // The exact age is not disclosed in this (manager/player-facing)
        // message; admins see ages on the review screen.
        if (($this->min_age !== null && $age < $this->min_age) || ($this->max_age !== null && $age > $this->max_age)) {
            return "{$player->name} does not meet this tournament's age requirement ({$this->ageRequirementLabel()}, counted on the start date).";
        }

        return null;
    }

    /**
     * Display label for the tournament type.
     */
    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? 'Basketball Tournament';
    }

    /**
     * Today's date in the tournament status timezone (Asia/Manila by default).
     */
    public static function today(): CarbonInterface
    {
        return Carbon::now(config('app.tournament_timezone', 'Asia/Manila'))->startOfDay();
    }

    /**
     * The lifecycle status for a date range, or null when either date is missing.
     *
     * Both dates are inclusive calendar days: upcoming before the start date,
     * ongoing from the start date through the end date, completed afterwards.
     */
    public static function statusForDates(mixed $startDate, mixed $endDate, ?CarbonInterface $today = null): ?string
    {
        if (blank($startDate) || blank($endDate)) {
            return null;
        }

        $today = ($today ?? static::today())->toDateString();
        $start = Carbon::parse($startDate)->toDateString();
        $end = Carbon::parse($endDate)->toDateString();

        if ($today < $start) {
            return 'upcoming';
        }

        return $today <= $end ? 'ongoing' : 'completed';
    }

    /**
     * The current status: derived from the dates when both are set, otherwise
     * the stored value (legacy records keep their status until edited).
     */
    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value, array $attributes) => static::statusForDates(
                $attributes['start_date'] ?? null,
                $attributes['end_date'] ?? null,
            ) ?? $value,
        );
    }

    /**
     * Whether the tournament is upcoming or ongoing (open for management and joining).
     */
    public function isManageable(): bool
    {
        return in_array($this->status, self::MANAGEABLE_STATUSES, true);
    }

    /**
     * Limit to tournaments whose current status is one of the given statuses.
     *
     * Mirrors the status accessor in SQL: dated tournaments are matched by
     * comparing their dates with today, undated ones by the stored status.
     *
     * @param  string|array<int, string>  $statuses
     */
    public function scopeWithStatus(Builder $query, string|array $statuses): void
    {
        $statuses = array_values(array_intersect(self::STATUSES, (array) $statuses));
        $today = static::today()->toDateString();
        $start = $this->qualifyColumn('start_date');
        $end = $this->qualifyColumn('end_date');

        $query->where(function ($query) use ($statuses, $today, $start, $end) {
            $query->where(function ($dated) use ($statuses, $today, $start, $end) {
                $dated->whereNotNull($start)
                    ->whereNotNull($end)
                    ->where(function ($matches) use ($statuses, $today, $start, $end) {
                        foreach ($statuses as $status) {
                            $matches->orWhere(fn ($range) => match ($status) {
                                'upcoming' => $range->whereDate($start, '>', $today),
                                'ongoing' => $range->whereDate($start, '<=', $today)->whereDate($end, '>=', $today),
                                'completed' => $range->whereDate($end, '<', $today),
                            });
                        }

                        if ($statuses === []) {
                            $matches->whereRaw('1 = 0');
                        }
                    });
            })->orWhere(function ($legacy) use ($statuses, $start, $end) {
                $legacy->where(fn ($missing) => $missing->whereNull($start)->orWhereNull($end))
                    ->whereIn($this->qualifyColumn('status'), $statuses);
            });
        });
    }

    /**
     * Limit to upcoming and ongoing tournaments.
     */
    public function scopeManageable(Builder $query): void
    {
        $query->withStatus(self::MANAGEABLE_STATUSES);
    }

    /**
     * Whether managers may browse the tournament as open (it has not started yet).
     */
    public function isOpenForApplications(): bool
    {
        return $this->status === 'upcoming';
    }

    /**
     * Limit to tournaments open to managers: upcoming only (Asia/Manila date).
     *
     * Browsing an open tournament grants no access; workspace access still
     * comes only from an approved application (see User::manageableTournaments).
     */
    public function scopeOpenForApplications(Builder $query): void
    {
        $query->withStatus('upcoming');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }

    /**
     * The saved bracket / fixtures (S4.9), if generated.
     */
    public function bracket(): HasOne
    {
        return $this->hasOne(Bracket::class);
    }

    /**
     * Managers' applications to take part (not team roster applications).
     */
    public function applications(): HasMany
    {
        return $this->hasMany(TournamentApplication::class);
    }
}
