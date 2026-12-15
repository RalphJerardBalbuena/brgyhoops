<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\TeamPayment;
use App\Support\TeamPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entry fee proof of payment (S4.3): manager upload, private viewing, and
 * admin verification. Every action checks authorization server-side.
 */
class PaymentProofController extends Controller
{
    /**
     * Manager submits or resubmits the team's proof image.
     */
    public function store(Request $request, Team $team): RedirectResponse
    {
        abort_unless((int) $team->user_id === (int) $request->user()->id, 403);

        $request->validate([
            'proof' => TeamPayments::proofRules(),
        ], [
            'proof.max' => 'The proof must not be larger than 10 MB. Try a screenshot of the receipt instead of a full-size photo.',
            'proof.uploaded' => 'The proof must not be larger than 10 MB. Try a screenshot of the receipt instead of a full-size photo.',
            'proof.mimes' => 'The proof must be a JPG, PNG or WebP image, or a PDF.',
            'proof.mimetypes' => 'The proof must be a JPG, PNG or WebP image, or a PDF.',
        ]);

        $problems = TeamPayments::submit($request->user(), $team, $request->file('proof'));

        return back()->with(
            $problems ? 'error' : 'success',
            $problems ? implode(' ', $problems) : 'Payment proof submitted. An administrator will verify it.'
        );
    }

    /**
     * Stream the proof image to an authorized viewer only. The file is on the
     * private disk, so there is no public URL to it.
     */
    public function show(Request $request, TeamPayment $payment): StreamedResponse
    {
        abort_unless(TeamPayments::canView($request->user(), $payment), 403);

        // Serve only files inside the private proofs folder, of an allowed type.
        abort_unless(TeamPayments::isSafeProofPath($payment->proof_path), 404);
        abort_unless(in_array($payment->proof_mime, TeamPayments::SERVABLE_MIME_TYPES, true), 404);

        $disk = Storage::disk(TeamPayments::DISK);
        abort_unless($disk->exists($payment->proof_path), 404);

        return $disk->response($payment->proof_path, 'payment-proof-'.$payment->id, [
            'Content-Type' => $payment->proof_mime,
            'Content-Disposition' => 'inline; filename="payment-proof-'.$payment->id.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    public function approve(Request $request, TeamPayment $payment): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $validated = $request->validate(['admin_note' => 'nullable|string|max:1000']);

        return $this->result(
            TeamPayments::review($payment, $request->user(), 'approved', $validated['admin_note'] ?? null),
            'Payment verified.'
        );
    }

    public function reject(Request $request, TeamPayment $payment): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $validated = $request->validate(['admin_note' => 'required|string|max:1000']);

        return $this->result(
            TeamPayments::review($payment, $request->user(), 'rejected', $validated['admin_note']),
            'Payment rejected. The manager can upload a new proof.'
        );
    }

    /**
     * @param  array<int, string>  $problems
     */
    private function result(array $problems, string $success): RedirectResponse
    {
        // Back to the review page the admin came from (team or manager
        // applications), falling back to the team applications page.
        return back(302, [], route('admin.team-applications.index'))
            ->with($problems ? 'error' : 'success', $problems ? implode(' ', $problems) : $success);
    }
}
