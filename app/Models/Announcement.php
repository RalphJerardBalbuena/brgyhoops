<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * An in-app announcement written by an admin.
 *
 * Drafts are visible only in the admin area. Published announcements are
 * shown publicly and to managers: general ones (no tournament) everywhere,
 * tournament ones on that tournament's pages.
 */
class Announcement extends Model
{
    public const STATUSES = [
        'draft' => 'Draft',
        'published' => 'Published',
    ];

    protected $fillable = ['title', 'body', 'status', 'tournament_id'];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    /**
     * Whether the announcements table exists (its migration has run).
     */
    public static function supported(): bool
    {
        static $supported = false;

        return $supported = $supported || Schema::hasTable('announcements');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /**
     * Published announcements, newest first.
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * General announcements plus those for the given tournament(s).
     *
     * @param  int|array<int, int>|null  $tournamentIds
     */
    public function scopeRelevantTo(Builder $query, int|array|null $tournamentIds): void
    {
        $ids = array_values(array_filter((array) $tournamentIds));

        $query->where(function (Builder $query) use ($ids) {
            $query->whereNull('tournament_id');

            if ($ids !== []) {
                $query->orWhereIn('tournament_id', $ids);
            }
        });
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
