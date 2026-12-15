<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Support\TournamentApplications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Read-only listing of open (upcoming) tournaments for team managers.
 *
 * Any team manager may browse these, assigned or not. Browsing grants
 * nothing: it never writes the session or the tournament_user pivot, and
 * workspace access still comes only from participation granted by an
 * approved application (User::manageableTournaments). Applying is handled by
 * ManagerTournamentApplicationController; these pages show its status.
 */
class ManagerOpenTournamentController extends Controller
{
    /**
     * List open tournaments, soonest first, flagging those already assigned.
     */
    public function index(): View
    {
        $tournaments = Tournament::openForApplications()
            ->orderByRaw('start_date IS NULL')
            ->orderBy('start_date')
            ->orderBy('name')
            ->get();

        $assignedIds = $this->assignedTournamentIds();

        // The manager's latest application per tournament (earlier rejected
        // ones are history), keyed by tournament.
        $applications = auth()->user()
            ->tournamentApplications()
            ->whereIn('tournament_id', $tournaments->modelKeys())
            ->orderBy('id')
            ->get()
            ->keyBy('tournament_id');

        return view('manager.open-tournaments.index', compact('tournaments', 'assignedIds', 'applications'));
    }

    /**
     * Show an open tournament's details; tournaments that are not open are not found.
     */
    public function show(Tournament $tournament): View
    {
        abort_unless($tournament->isOpenForApplications(), 404);

        $isAssigned = in_array($tournament->id, $this->assignedTournamentIds(), true);

        // The latest application decides the current state; earlier ones are history.
        $application = TournamentApplications::latestApplication(auth()->user(), $tournament);

        // Whether a conflict-closed or rejected application could be followed
        // by a new submission now. Only decides what the page offers;
        // submitting rechecks everything on the server.
        $reapplyProblems = in_array($application?->status, ['conflict', 'rejected'], true)
            ? TournamentApplications::submissionProblems(auth()->user(), $tournament)
            : [];

        // S4.5: the manager's own team here (required before applying).
        $team = TournamentApplications::ownTeam(auth()->user(), $tournament);
        $team?->loadCount(['players as approved_players_count' => fn ($query) => $query->where('player_team.status', 'approved')]);

        // First application: what still blocks it (the server rechecks on submit).
        $applyProblems = ! $isAssigned && $application === null
            ? TournamentApplications::submissionProblems(auth()->user(), $tournament)
            : [];

        return view('manager.open-tournaments.show', compact('tournament', 'isAssigned', 'application', 'reapplyProblems', 'applyProblems', 'team'));
    }

    /**
     * Create the manager's team in an open tournament so they can apply (S4.5).
     *
     * Creating a team grants no workspace access; the team is owned by the
     * signed-in manager and tied to this tournament from the route only.
     */
    public function storeTeam(Request $request, Tournament $tournament): RedirectResponse
    {
        abort_unless($tournament->isOpenForApplications(), 404);

        $manager = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('teams', 'name')->where('tournament_id', $tournament->id)],
            'short_name' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:2000'],
        ], [
            'name.unique' => 'Another team in this tournament already uses that name.',
        ]);

        $redirect = redirect()->route('manager.open-tournaments.show', $tournament);

        $created = DB::transaction(function () use ($manager, $tournament, $validated) {
            // Serialize per manager so a double submit cannot create two teams.
            User::whereKey($manager->id)->lockForUpdate()->first();

            if (TournamentApplications::ownTeam($manager, $tournament)) {
                return false;
            }

            $tournament->teams()->create([
                'user_id' => $manager->id,
                'name' => $validated['name'],
                'short_name' => $validated['short_name'] ?? null,
                'description' => $validated['description'] ?? null,
            ]);

            return true;
        });

        return $created
            ? $redirect->with('success', 'Team created. You can now apply to this tournament.')
            : $redirect->with('error', 'You already have a team in this tournament.');
    }

    /**
     * Delete the manager's unused pre-application team (finding #5).
     */
    public function destroyTeam(Request $request, Tournament $tournament, Team $team): RedirectResponse
    {
        abort_unless((int) $team->tournament_id === (int) $tournament->id, 404);
        abort_unless((int) $team->user_id === (int) $request->user()->id, 403);

        $problems = DB::transaction(function () use ($request, $team) {
            $locked = Team::whereKey($team->id)->lockForUpdate()->first();

            if (! $locked) {
                return ['This team no longer exists.'];
            }

            if ($problems = TournamentApplications::teamDeletionProblems($request->user(), $locked)) {
                return $problems;
            }

            $locked->delete();

            return [];
        });

        $redirect = $tournament->isOpenForApplications()
            ? redirect()->route('manager.open-tournaments.show', $tournament)
            : redirect()->route('manager.open-tournaments.index');

        return $problems
            ? $redirect->with('error', implode(' ', $problems))
            : $redirect->with('success', 'Team deleted.');
    }

    /**
     * IDs of tournaments the signed-in manager is assigned to.
     *
     * @return array<int, int>
     */
    private function assignedTournamentIds(): array
    {
        return auth()->user()
            ->tournaments()
            ->pluck('tournaments.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
