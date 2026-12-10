<?php

namespace App\Http\Controllers;

use App\Models\Bracket;
use App\Models\Tournament;
use App\Support\Brackets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * S4.9: admin bracket generation and the read-only bracket views.
 *
 * Matchups are generated and saved on the server (App\Support\Brackets);
 * viewing never generates or reshuffles anything.
 */
class BracketController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless(
            auth()->check() && auth()->user()->role === 'admin',
            403,
            'Access denied. Administrators only.'
        );
    }

    /**
     * Admin bracket page: the saved bracket (or the generate form).
     */
    public function admin(Tournament $tournament): View
    {
        $this->authorizeAdmin();
        abort_unless(Bracket::supported(), 404);

        $bracket = $this->loadBracket($tournament);
        $eligibleTeams = Brackets::eligibleTeams($tournament);
        $problems = Brackets::generationProblems($tournament, $eligibleTeams);
        $started = $bracket ? Brackets::hasStarted($bracket) : false;

        return view('admin.tournaments.bracket', compact('tournament', 'bracket', 'eligibleTeams', 'problems', 'started'));
    }

    /**
     * Generate the bracket, or regenerate it with explicit confirmation.
     *
     * Regenerating requires `confirm_regenerate`; if games have started it
     * also requires `override_started` and the tournament name typed into
     * `confirm_name`. Those games are kept, only unlinked from old fixtures.
     */
    public function generate(Request $request, Tournament $tournament): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless(Bracket::supported(), 404);

        $validated = $request->validate([
            'confirm_regenerate' => 'nullable|boolean',
            'override_started' => 'nullable|boolean',
            'confirm_name' => 'nullable|string|max:255',
        ]);

        $regenerate = (bool) ($validated['confirm_regenerate'] ?? false);
        $override = (bool) ($validated['override_started'] ?? false);
        $redirect = redirect()->route('admin.tournaments.bracket', $tournament);

        if ($override && trim((string) ($validated['confirm_name'] ?? '')) !== $tournament->name) {
            return $redirect->with('error', 'Type the tournament name exactly to confirm regenerating a bracket whose games have started.');
        }

        $problems = Brackets::generate($tournament, $request->user(), $regenerate, $override);

        if ($problems !== []) {
            return $redirect->with('error', implode(' ', $problems));
        }

        return $redirect
            ->with('success', $regenerate ? 'Bracket regenerated.' : 'Bracket generated.')
            // Play the reveal animation once, on this redirect only.
            ->with('bracket_reveal', true);
    }

    /**
     * Read-only bracket for everyone (public visitors, managers, players).
     * Shows only team names and fixtures; no private information.
     */
    public function show(Tournament $tournament): View
    {
        abort_unless(Bracket::supported(), 404);

        $bracket = $this->loadBracket($tournament);

        return view('public.bracket', compact('tournament', 'bracket'));
    }

    private function loadBracket(Tournament $tournament): ?Bracket
    {
        return $tournament->bracket()
            ->with(['matches.homeTeam', 'matches.awayTeam', 'matches.winner', 'matches.games'])
            ->first();
    }
}
