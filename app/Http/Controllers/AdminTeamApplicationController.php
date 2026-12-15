<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\TeamApplicationReviewed;
use App\Support\RosterRules;
use App\Support\SafeNotifier;
use App\Support\TeamPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminTeamApplicationController extends Controller
{
    /**
     * Ensure only admins can manage team applications.
     */
    private function authorizeAdmin(): void
    {
        abort_unless(
            auth()->check() && auth()->user()->role === 'admin',
            403,
            'Access denied. Administrators only.'
        );
    }

    /**
     * Display submitted team applications.
     */
    public function index(): View
    {
        $this->authorizeAdmin();

        // S4.6: the complete submitted player list (every status, with the
        // admin review fields), not only the approved roster.
        $playerReview = Team::supportsPlayerReview();

        $applications = Team::with(array_merge([
            'tournament',
            'manager',
            'roster' => fn ($query) => $query->orderBy('name'),
        ], $playerReview ? ['submittedPlayers' => fn ($query) => $query->orderBy('name')] : [],
            Tournament::supportsEntryFee() ? ['payment'] : []))
            ->whereIn('application_status', [
             'pending',
             'approved',
             'rejected',
            ])
            ->orderByRaw("
                CASE
                    WHEN application_status = 'pending' THEN 0
                    WHEN application_status = 'rejected' THEN 1
                    WHEN application_status = 'approved' THEN 2
                    ELSE 3
                END
            ")
            ->orderByDesc('applied_at')
            ->get();

        // Managers' tournament requests (step 1) are shown above the teams.
        $managerRequests = AdminTournamentApplicationController::managerRequestData();

        return view('admin.team-applications', compact('applications', 'playerReview', 'managerRequests'));
    }

    /**
     * Reject one player of a submitted team with a required reason (S4.7).
     *
     * Only that player's row changes (kept as history with the reason); the
     * team's own application status is untouched.
     */
    public function rejectPlayer(Request $request, Team $team, int $playerId): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless(Team::supportsPlayerReview(), 404);

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $redirect = redirect()->route('admin.team-applications.index');

        if (! in_array($team->application_status, RosterRules::PLAYER_REVIEW_STATUSES, true)) {
            return $redirect->with('error', 'Players can be reviewed only on submitted or approved teams.');
        }

        $updated = DB::table('player_team')
            ->where('team_id', $team->id)
            ->where('player_id', $playerId)
            ->whereIn('status', ['pending', 'approved'])
            ->update([
                'status' => RosterRules::ADMIN_REJECTED,
                'rejection_reason' => $validated['rejection_reason'],
                'rejected_at' => now(),
                'rejected_by' => auth()->id(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return $redirect->with('error', 'That player is not on this team\'s submitted list.');
        }

        $player = User::find($playerId);

        return $redirect->with(
            'success',
            ($player?->name ?? 'The player').' was rejected from '.$team->name.'. The team itself was not rejected; set a replacement deadline so the manager can replace the player.'
        );
    }

    /**
     * Set (or change) the team's single player replacement deadline (S4.8).
     */
    public function setReplacementDeadline(Request $request, Team $team): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless(Team::supportsPlayerReview(), 404);

        $validated = $request->validate([
            'replacement_deadline' => 'required|date',
        ]);

        $redirect = redirect()->route('admin.team-applications.index');

        if (! in_array($team->application_status, RosterRules::PLAYER_REVIEW_STATUSES, true)) {
            return $redirect->with('error', 'A replacement deadline can be set only on submitted or approved teams.');
        }

        // Organizers enter local (Asia/Manila) time; it is stored in UTC.
        $deadline = RosterRules::deadlineFromLocal($validated['replacement_deadline']);

        if ($deadline->lte(now())) {
            return $redirect->withErrors(['replacement_deadline' => 'The replacement deadline must be in the future.']);
        }

        $team->forceFill(['replacement_deadline' => $deadline])->save();

        return $redirect->with('success', 'Replacement deadline for '.$team->name.' set to '.RosterRules::localDeadline($team)->format('M d, Y h:i A').' (Philippine time).');
    }

    /**
     * Approve a pending team application.
     */
    public function approve(Request $request, Team $team): RedirectResponse
    {
        $this->authorizeAdmin();

        if ($team->application_status !== 'pending') {
            return redirect()
                ->route('admin.team-applications.index')
                ->with('error', 'Only pending applications can be approved.');
        }

        $validated = $request->validate([
            'admin_review_note' => 'nullable|string|max:1000',
        ]);

        if ($problems = RosterRules::approvalProblems($team)) {
            return redirect()
                ->route('admin.team-applications.index')
                ->with('error', $team->name.': '.implode(' ', $problems).' Reject it with a reason so the manager can fix the roster.');
        }

        // S4.3: a paid tournament needs a verified entry fee payment first.
        if ($paymentProblem = TeamPayments::approvalProblem($team)) {
            return redirect()
                ->route('admin.team-applications.index')
                ->with('error', $team->name.': '.$paymentProblem.' Verify the payment before approving the team.');
        }

        $team->application_status = 'approved';
        $team->reviewed_at = now();
        $team->admin_review_note = $validated['admin_review_note'] ?? null;
        $team->save();

        SafeNotifier::send($team->manager, new TeamApplicationReviewed($team));

        return redirect()
            ->route('admin.team-applications.index')
            ->with('success', 'Team application approved successfully.');
    }

    /**
     * Reject a pending team application.
     */
    public function reject(Request $request, Team $team): RedirectResponse
    {
        $this->authorizeAdmin();

        // Pending teams, or approved teams flagged for roster review after
        // player rejections (an explicit admin decision, never automatic).
        $flaggedApproved = $team->application_status === 'approved' && RosterRules::reviewProblems($team) !== [];

        if ($team->application_status !== 'pending' && ! $flaggedApproved) {
            return redirect()
                ->route('admin.team-applications.index')
                ->with('error', 'Only pending applications can be rejected.');
        }

        $validated = $request->validate([
            'admin_review_note' => 'required|string|max:1000',
        ]);

        $team->application_status = 'rejected';
        $team->admin_review_note = $validated['admin_review_note'];
        $team->reviewed_at = now();
        $team->save();

        SafeNotifier::send($team->manager, new TeamApplicationReviewed($team));

        return redirect()
            ->route('admin.team-applications.index')
            ->with(
                'success',
                'Team application rejected. The manager can review the reason and resubmit.'
            );
    }
}
