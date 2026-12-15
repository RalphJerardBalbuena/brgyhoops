<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Support\TournamentApplications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Admin review of managers' tournament applications.
 *
 * Separate from AdminTeamApplicationController, which reviews team rosters.
 */
class AdminTournamentApplicationController extends Controller
{
    /**
     * Ensure only admins can review tournament applications.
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
     * Data for the Manager Requests section of the Applications page:
     * applications, pending first, newest first within each status.
     *
     * @return array<string, mixed>
     */
    public static function managerRequestData(): array
    {
        $applications = TournamentApplication::with(['tournament', 'manager'])
            ->orderByRaw("
                CASE
                    WHEN status = 'pending' THEN 0
                    WHEN status = 'rejected' THEN 1
                    WHEN status = 'conflict' THEN 2
                    WHEN status = 'approved' THEN 3
                    ELSE 4
                END
            ")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        // Managers may reapply after a rejection: group each manager's
        // applications per tournament so the latest one is the active
        // application and earlier ones are shown as history.
        $attempts = $applications
            ->groupBy(fn (TournamentApplication $application) => $application->tournament_id.':'.$application->user_id)
            ->map(fn ($group) => $group->sortBy('id')->values());

        $latestIds = $attempts->map(fn ($group) => $group->last()->id)->values()->all();

        // S4.5/S4.6: each applicant's own team and its submitted players,
        // so the admin sees who is entering before deciding.
        $playerReview = Team::supportsPlayerReview();

        $teams = Team::with(array_merge(
            ['tournament', 'roster'],
            $playerReview ? ['submittedPlayers' => fn ($query) => $query->orderBy('name')] : [],
            // The team's entry fee proof, so it can be inspected before approving.
            Tournament::supportsEntryFee() ? ['payment'] : []
        ))
            ->whereIn('tournament_id', $applications->pluck('tournament_id')->unique())
            ->whereIn('user_id', $applications->pluck('user_id')->unique())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Team $team) => $team->tournament_id.':'.$team->user_id);

        return compact('applications', 'teams', 'playerReview', 'attempts', 'latestIds');
    }

    /**
     * Approve a pending application, granting the manager workspace access.
     */
    public function approve(TournamentApplication $application): RedirectResponse
    {
        $this->authorizeAdmin();

        $problems = TournamentApplications::approve($application);

        return $this->result($problems, 'Application approved. The manager can now open the tournament workspace.');
    }

    /**
     * Reject a pending application, with an optional reason.
     */
    public function reject(Request $request, TournamentApplication $application): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'admin_review_note' => 'nullable|string|max:1000',
        ]);

        $problems = TournamentApplications::reject($application, $validated['admin_review_note'] ?? null);

        return $this->result($problems, 'Application rejected.');
    }

    /**
     * @param  array<int, string>  $problems
     */
    private function result(array $problems, string $success): RedirectResponse
    {
        $redirect = redirect()->to(route('admin.team-applications.index').'#manager-requests');

        return $problems === []
            ? $redirect->with('success', $success)
            : $redirect->with('error', implode(' ', $problems));
    }
}
