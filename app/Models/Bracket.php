<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/**
 * A tournament's saved bracket / fixture list (S4.9). Generated only on
 * the server by App\Support\Brackets; at most one per tournament.
 */
class Bracket extends Model
{
    protected $fillable = [];

    protected $casts = [
        'generated_at' => 'datetime',
    ];

    /**
     * Whether the bracket tables exist (their migration has run).
     */
    public static function supported(): bool
    {
        // Checked on every game save, so remember a positive answer.
        static $supported = false;

        return $supported = $supported
            || (Schema::hasTable('brackets')
                && Schema::hasColumn('games', 'bracket_match_id')
                && Schema::hasColumn('brackets', 'pre_draw_max_game_id'));
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(BracketMatch::class)
            ->orderByRaw("CASE stage WHEN 'round_robin' THEN 0 WHEN 'group' THEN 1 ELSE 2 END")
            ->orderBy('group_number')
            ->orderBy('round')
            ->orderBy('position');
    }

    public function formatLabel(): string
    {
        return Tournament::TOURNAMENT_FORMATS[$this->format] ?? $this->format;
    }
}
