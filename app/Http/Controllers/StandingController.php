<?php

namespace App\Http\Controllers;

use App\Models\StandingAdjustment;
use App\Models\Team;
use App\Support\Standings;
use Illuminate\Http\Request;

class StandingController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        $activeTournamentId = session('active_tournament_id');

        if (! $activeTournamentId) {
            return redirect()->route('tournaments.index');
        }

        $activeTournament = $user->manageableTournaments()
            ->where('tournaments.id', $activeTournamentId)
            ->first();

        if (! $activeTournament) {
            session()->forget('active_tournament_id');

            return redirect()->route('tournaments.index');
        }

        $standings = Standings::forTournament($activeTournament);

        $adjustmentsSupported = StandingAdjustment::supported();

        return view('standings.index', compact(
            'activeTournament',
            'standings',
            'adjustmentsSupported'
        ));
    }

    /**
     * Officially eliminate an approved team from the selected, ongoing tournament.
     *
     * Records teams.eliminated_at only. It releases the team's manager from the
     * overlapping-tournament rule but approves nothing; any new tournament
     * still needs an approved application.
     */
    public function eliminate(Team $team)
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'admin', 403);

        $activeTournamentId = session('active_tournament_id');

        if (! $activeTournamentId) {
            return redirect()->route('tournaments.index');
        }

        $activeTournament = $user->manageableTournaments()
            ->where('tournaments.id', $activeTournamentId)
            ->first();

        if (! $activeTournament) {
            session()->forget('active_tournament_id');

            return redirect()->route('tournaments.index');
        }

        if ($team->tournament_id !== $activeTournament->id) {
            abort(403);
        }

        $redirect = redirect()->route('standings.index');

        if ($activeTournament->status !== 'ongoing') {
            return $redirect->with('error', 'Teams can only be eliminated while the tournament is ongoing.');
        }

        // Compare-and-set: only an approved, not yet eliminated team is updated.
        $updated = Team::whereKey($team->id)
            ->where('application_status', 'approved')
            ->whereNull('eliminated_at')
            ->update(['eliminated_at' => now(), 'updated_at' => now()]);

        if ($updated !== 1) {
            return $redirect->with('error', $team->application_status === 'approved'
                ? "{$team->name} has already been eliminated."
                : 'Only approved teams can be eliminated.');
        }

        return $redirect->with('success', "{$team->name} has been marked as eliminated.");
    }

    /**
     * Admin correction to a team's wins/losses/points, with a required reason.
     *
     * Stored as a separate adjustment (who, when, why) and added on top of the
     * results from games, so game scores stay the single source of results.
     */
    public function adjust(Request $request, Team $team)
    {
        $user = $request->user();

        abort_unless($user && $user->role === 'admin', 403);

        $activeTournament = $user->manageableTournaments()
            ->where('tournaments.id', session('active_tournament_id'))
            ->first();

        if (! $activeTournament) {
            return redirect()->route('tournaments.index');
        }

        abort_unless($team->tournament_id === $activeTournament->id, 403);

        $redirect = redirect()->to(route('standings.index').'#team-'.$team->id);

        if (! StandingAdjustment::supported()) {
            return $redirect->with('error', 'Standing adjustments are not available yet.');
        }

        $errorBag = 'adjust_'.$team->id;
        $validated = $request->validateWithBag($errorBag, [
            'wins' => 'nullable|integer|between:-50,50',
            'losses' => 'nullable|integer|between:-50,50',
            'points' => 'nullable|integer|between:-100,100',
            'reason' => 'required|string|min:5|max:500',
        ], [
            'reason.required' => 'Enter a reason for the adjustment.',
            'reason.min' => 'Enter a reason for the adjustment (at least 5 characters).',
        ]);

        $changes = [
            'wins' => (int) ($validated['wins'] ?? 0),
            'losses' => (int) ($validated['losses'] ?? 0),
            'points' => (int) ($validated['points'] ?? 0),
        ];

        if (array_filter($changes) === []) {
            return back()->withErrors(['wins' => 'Change at least one of wins, losses or points.'], $errorBag)->withInput();
        }

        $adjustment = StandingAdjustment::create($changes + [
            'tournament_id' => $activeTournament->id,
            'team_id' => $team->id,
            'user_id' => $user->id,
            'reason' => trim($validated['reason']),
        ]);

        return $redirect->with('success', "Standing adjusted for {$team->name}: {$adjustment->summary()}.");
    }
}
