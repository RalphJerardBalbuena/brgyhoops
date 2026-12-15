<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Game;
use App\Models\Tournament;
use App\Support\Standings;
use Illuminate\Http\Request;

class TournamentController extends Controller
{
    /**
     * Show the upcoming and ongoing tournaments the logged-in user may manage.
     */
    public function index()
    {
        $tournaments = auth()->user()
            ->manageableTournaments()
            ->orderBy('tournaments.name')
            ->get();

        $activeTournamentId = (int) session('active_tournament_id');

        return view('tournaments.index', compact('tournaments', 'activeTournamentId'));
    }

    /**
     * Select a tournament and store it as the active tournament.
     */
    public function select(Request $request, Tournament $tournament)
    {
        $user = auth()->user();

        if (! $user->manageableTournaments()->where('tournaments.id', $tournament->id)->exists()) {
            abort(403);
        }

        session(['active_tournament_id' => $tournament->id]);

        if ($user->role === 'admin') {
            return redirect()->route('games.index');
        }

        return redirect('/manager');
    }

    /**
     * Show the manager dashboard with the active tournament.
     */
    public function managerDashboard()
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

        // The manager's own teams in this tournament, with their rosters.
        $teams = $activeTournament->teams()
            ->where('user_id', $user->id)
            ->with(['roster' => fn ($query) => $query->orderBy('name')])
            ->withCount([
                'players as pending_requests_count' => fn ($query) => $query->where('player_team.status', 'pending'),
            ])
            ->orderBy('name')
            ->get();

        // The next 3 scheduled games involving the manager's teams.
        $teamIds = $teams->pluck('id');
        $upcomingGames = $teamIds->isEmpty() ? collect() : Game::query()
            ->where('tournament_id', $activeTournament->id)
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>=', now())
            ->where(fn ($query) => $query->whereIn('home_team_id', $teamIds)->orWhereIn('away_team_id', $teamIds))
            ->with(['homeTeam', 'awayTeam'])
            ->orderBy('scheduled_at')
            ->limit(3)
            ->get();

        // General announcements plus those for the active tournament.
        $announcements = self::publishedAnnouncements($activeTournament->id);

        return view('manager.dashboard', compact('activeTournament', 'teams', 'upcomingGames', 'announcements'));
    }

    /**
     * Show the admin dashboard with tournament context.
     */
    public function adminDashboard()
    {
        $user = auth()->user();

        if ($user->role !== 'admin') {
            abort(403);
        }

        $tournaments = Tournament::withCount(['teams', 'games'])
            ->orderBy('name')
            ->get();

        return view('admin.dashboard', compact('tournaments'));
    }

    /**
     * Show the default public tournament dashboard.
     *
     * Opens the first ongoing tournament, or the first upcoming
     * tournament if there is no ongoing tournament.
     */
    public function publicDashboard()
    {
        // Status is derived from the dates, so order in PHP rather than SQL.
        $tournament = Tournament::manageable()
            ->get()
            ->sortBy([
                fn (Tournament $a, Tournament $b) => ($a->status === 'ongoing' ? 0 : 1) <=> ($b->status === 'ongoing' ? 0 : 1),
                fn (Tournament $a, Tournament $b) => (string) $a->start_date?->toDateString() <=> (string) $b->start_date?->toDateString(),
            ])
            ->first();

        if (! $tournament) {
            return view('public.dashboard', [
                'tournament' => null,
                'teams' => collect(),
                'games' => collect(),
                'results' => collect(),
                'standings' => [],
                'announcements' => self::publishedAnnouncements(null),
            ]);
        }

        return redirect()->route('public.tournament', $tournament);
    }

    /**
     * Show the public dashboard for a specific tournament.
     */
    public function publicTournamentDashboard(Tournament $tournament)
    {
        $teams = $tournament->teams()
            ->where('application_status', 'approved')
            ->orderBy('name')
            ->get();

        $games = $tournament->games()
            ->with(['homeTeam', 'awayTeam'])
            ->where('status', 'scheduled')
            ->orderBy('scheduled_at')
            ->get();

        // S4.10: published results and standings. Only approved teams are
        // public; draft/pending/rejected entries stay private.
        $results = $tournament->games()
            ->with(['homeTeam', 'awayTeam'])
            ->where('status', 'completed')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->orderByDesc('scheduled_at')
            ->get();

        $standings = array_values(array_filter(
            Standings::forTournament($tournament),
            fn (array $row) => $row['team']->application_status === 'approved'
        ));

        $announcements = self::publishedAnnouncements($tournament->id);

        return view('public.dashboard', compact(
            'tournament',
            'teams',
            'games',
            'results',
            'standings',
            'announcements'
        ));
    }

    /**
     * Latest published announcements: general ones plus those for the given
     * tournament(s). Never drafts. Empty before the announcements migration.
     *
     * @param  int|array<int, int>|null  $tournamentIds
     */
    public static function publishedAnnouncements(int|array|null $tournamentIds, int $limit = 3)
    {
        if (! Announcement::supported()) {
            return collect();
        }

        return Announcement::published()
            ->relevantTo($tournamentIds)
            ->with('tournament:id,name')
            ->limit($limit)
            ->get();
    }
}
