<?php

namespace App\Support;

use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Entry fee proof of payment (S4.3).
 *
 * One TeamPayment row per team. A free tournament (₱0) needs no proof; a
 * paid one needs an approved proof before the team can be approved. Proof
 * images are stored on the private "local" disk (storage/app/private), never
 * under public/, and are served only by PaymentProofController.
 */
class TeamPayments
{
    public const DISK = 'local';

    /** 10 MB: matches PHP upload_max_filesize on the server (post_max_size and nginx: 12M). */
    public const MAX_KILOBYTES = 10240;

    public const MIMES = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    /**
     * Content types a stored proof may be served as (matches the upload rules).
     */
    public const SERVABLE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /**
     * Whether a stored path stays inside the private proofs folder (no
     * traversal, no absolute paths, no stray characters).
     */
    public static function isSafeProofPath(?string $path): bool
    {
        return is_string($path)
            && preg_match('#^payment-proofs/\d+/[A-Za-z0-9._-]+$#', $path) === 1
            && ! str_contains($path, '..');
    }

    /**
     * Validation rules for an uploaded proof (photo/screenshot or PDF).
     *
     * @return array<int, mixed>
     */
    public static function proofRules(): array
    {
        return [
            'bail',
            'required',
            // Over PHP's upload_max_filesize: Laravel fails it as "uploaded" (message in the controller).
            'file',
            // iPhone HEIC photos cannot be converted on the server: say so clearly.
            function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value instanceof UploadedFile
                    && in_array(strtolower($value->getClientOriginalExtension()), ['heic', 'heif'], true)) {
                    $fail('iPhone HEIC photos are not supported. Upload a screenshot of the receipt, or set Settings > Camera > Formats to "Most Compatible" and take the photo again.');
                }
            },
            'mimes:'.implode(',', self::MIMES),
            'mimetypes:'.implode(',', self::SERVABLE_MIME_TYPES),
            'max:'.self::MAX_KILOBYTES,
        ];
    }

    /**
     * Reasons the manager may not submit (or resubmit) proof for the team.
     *
     * @return array<int, string>
     */
    public static function submissionProblems(User $manager, Team $team): array
    {
        if ($manager->role !== 'team_manager' || (int) $team->user_id !== (int) $manager->id) {
            return ['You can only submit payment for your own team.'];
        }

        $tournament = $team->tournament;

        if (! $tournament || ! $tournament->requiresPayment()) {
            return ['This tournament has no entry fee, so no payment proof is needed.'];
        }

        if (! $tournament->isManageable()) {
            return ['This tournament is no longer accepting payments.'];
        }

        if ($team->application_status === 'approved') {
            return ['This team has already been approved.'];
        }

        $payment = $team->payment;

        if ($payment?->status === 'pending') {
            return ['Your payment proof is awaiting verification.'];
        }

        if ($payment?->status === 'approved') {
            return ['Your payment has already been verified.'];
        }

        return [];
    }

    /**
     * Store the proof privately and create or replace the team's payment
     * record. Returns the problems, empty on success.
     *
     * A resubmission replaces the rejected proof on the same row (one
     * payment per team); the earlier file is kept on the private disk.
     *
     * @return array<int, string>
     */
    public static function submit(User $manager, Team $team, UploadedFile $file): array
    {
        $path = null;

        try {
            return DB::transaction(function () use ($manager, $team, $file, &$path) {
                $team = Team::whereKey($team->id)->lockForUpdate()->first();

                if ($problems = self::submissionProblems($manager, $team)) {
                    return $problems;
                }

                // Random file name; the client's file name is never used.
                $stored = $file->store('payment-proofs/'.$team->tournament_id, self::DISK);

                if ($stored === false) {
                    return ['The proof could not be saved. Please try again.'];
                }

                $path = $stored;

                $payment = $team->payment ?? new TeamPayment;
                $superseded = $payment->exists ? $payment->proof_path : null;

                // Remove the replaced proof only once the new one is committed.
                if ($superseded && $superseded !== $path) {
                    DB::afterCommit(fn () => self::deleteIfUnreferenced($superseded));
                }

                $payment->forceFill([
                    'team_id' => $team->id,
                    'tournament_id' => $team->tournament_id,
                    'submitted_by' => $manager->id,
                    'amount' => $team->tournament->entry_fee,
                    'proof_path' => $path,
                    'proof_mime' => $file->getMimeType(),
                    'status' => 'pending',
                    'admin_note' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'submitted_at' => now(),
                ])->save();

                return [];
            });
        } catch (\Throwable $exception) {
            // Do not leave an orphaned private file behind on failure.
            if ($path) {
                Storage::disk(self::DISK)->delete($path);
            }

            throw $exception;
        }
    }

    /**
     * Delete a private proof file unless a payment record still points to it.
     * Never touches anything outside the payment-proofs directory.
     */
    public static function deleteIfUnreferenced(?string $path): void
    {
        if (! $path || ! str_starts_with($path, 'payment-proofs/') || str_contains($path, '..')) {
            return;
        }

        if (TeamPayment::where('proof_path', $path)->exists()) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
    }

    /**
     * Review a pending payment (compare-and-set, so only one review wins).
     * Returns the problems, empty on success.
     *
     * @return array<int, string>
     */
    public static function review(TeamPayment $payment, User $admin, string $status, ?string $note): array
    {
        $updated = TeamPayment::whereKey($payment->id)
            ->where('status', 'pending')
            ->update([
                'status' => $status,
                'admin_note' => $note,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        return $updated === 1 ? [] : ['Only payments pending verification can be reviewed.'];
    }

    /**
     * Why the team cannot be approved yet because of its payment, or null.
     */
    public static function approvalProblem(Team $team): ?string
    {
        if (! Tournament::supportsEntryFee() || ! $team->tournament?->requiresPayment()) {
            return null;
        }

        return match ($team->payment?->status) {
            'approved' => null,
            'pending' => 'The entry fee payment is still pending verification.',
            'rejected' => 'The entry fee payment proof was rejected and has not been resubmitted.',
            default => 'No entry fee payment proof has been submitted.',
        };
    }

    /**
     * Whether the user may view the payment's proof image: admins, and the
     * manager of the team that submitted it. Never the public or players.
     */
    public static function canView(?User $user, TeamPayment $payment): bool
    {
        if (! $user) {
            return false;
        }

        return $user->role === 'admin'
            || ($user->role === 'team_manager' && (int) $payment->team?->user_id === (int) $user->id);
    }
}
