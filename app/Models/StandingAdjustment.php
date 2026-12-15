<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * An admin correction to a team's standing, with the reason and who made it.
 */
class StandingAdjustment extends Model
{
    protected $fillable = ['tournament_id', 'team_id', 'user_id', 'wins', 'losses', 'points', 'reason'];

    protected $casts = ['wins' => 'integer', 'losses' => 'integer', 'points' => 'integer'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** False until the migration has run, so standings keep working before it. */
    public static function supported(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasTable('standing_adjustments');
    }

    /** e.g. "+1 W, −2 pts". */
    public function summary(): string
    {
        $parts = [];
        foreach (['wins' => 'W', 'losses' => 'L', 'points' => 'pts'] as $field => $label) {
            if ($this->{$field} !== 0) {
                $parts[] = ($this->{$field} > 0 ? '+' : '−').abs($this->{$field}).' '.$label;
            }
        }

        return implode(', ', $parts);
    }
}
