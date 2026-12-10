<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A team's proof of payment for a tournament entry fee (S4.3).
 *
 * Status moves pending → approved | rejected; a rejected proof can be
 * replaced, which returns it to pending. The image is on the private
 * "local" disk and is served only through PaymentProofController after an
 * authorization check. proof_path is hidden so it is never serialized.
 */
class TeamPayment extends Model
{
    public const STATUS_LABELS = [
        'pending' => 'Pending Verification',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    /**
     * Status and review fields are written only by the review workflow.
     */
    protected $fillable = [];

    protected $hidden = ['proof_path'];

    protected $casts = [
        'amount' => 'decimal:2',
        'reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
