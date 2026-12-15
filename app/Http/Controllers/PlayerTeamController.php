<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Notifications\PlayerJoinRequestReceived;
use App\Notifications\PlayerJoinRequestReviewed;
use App\Notifications\PlayerJoinRequestSubmitted;
use App\Support\PlayerTournaments;
use App\Support\RosterRules;
use App\Support\SafeNotifier;
use App\Support\Standings;
use App\Support\TournamentApplications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlayerTeamController extends Controller
{
    /**
     * Player hub for the selected tournament: own team + roster, own requests,
     * teams accepting players, and approved (participating) teams.
     */
    public function index()
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'player', 403);

        $tournaments = PlayerTournaments::selectable($user);
        $activeTournament = PlayerTournaments::current($user, $tournaments);
        $readOnly = $activeTournament ? PlayerTournaments::isReadOnly($activeTournament) : true;

        // Membership comes from the persisted approved player_team row only.
        $myTeam = $activeTournament ? PlayerTournaments::membership($user, $activeTournament) : null;
        $myTeam?->load(['manager', 'roster' => fn ($query) => $query->orderBy('name')]);

        // This player's join requests (any status) for teams in this tournament.
        $myRequests = $activeTournament
            ? $user->joinedTeams()->where('teams.tournament_id', $activeTournament->id)->get()->keyBy('id')
            : collect();

        $withRosterCount = [
            'players as approved_players_count' => fn ($query) => $query->where('player_team.status', 'approved'),
        ];

        // Teams whose roster can still change (draft/rejected) accept requests,
        // as do submitted teams inside their replacement window (S4.8; the
        // join itself rechecks every rule).
        $teams = $activeTournament && ! $readOnly && ! $myTeam
            ? $activeTournament->teams()
                ->with('manager')
                ->where(fn ($query) => TournamentApplications::scopeOpenToPlayers($query))
                ->where(function ($query) {
                    $query->whereIn('application_status', RosterRules::EDITABLE_STATUSES);

                    if (Team::supportsPlayerReview()) {
                        $query->orWhere(fn ($open) => $open
                            ->whereIn('application_status', RosterRules::PLAYER_REVIEW_STATUSES)
                            ->where('replacement_deadline', '>=', now())
                            ->whereExists(fn ($rejected) => $rejected->from('player_team')
                                ->whereColumn('player_team.team_id', 'teams.id')
                                ->where('player_team.status', RosterRules::ADMIN_REJECTED)));
                    }
                })
                ->withCount($withRosterCount)
                ->orderBy('name')
                ->get()
                ->each(fn (Team $team) => $team->setRelation('tournament', $activeTournament))
            : collect();

        // Approved teams are public participants; only counts, not other rosters.
        $participatingTeams = $activeTournament
            ? $activeTournament->teams()
                ->where('application_status', 'approved')
                ->withCount($withRosterCount)
                ->orderBy('name')
                ->get()
            : collect();

        // Ongoing and upcoming tournaments the player is playing in, with venue and next game.
        $myTournaments = PlayerTournaments::myTournaments($user);

        return view('player.teams', compact(
            'myTournaments',
            'tournaments',
            'activeTournament',
            'readOnly',
            'myTeam',
            'myRequests',
            'teams',
            'participatingTeams'
        ));
    }

    /**
     * Switch the player's selected tournament.
     */
    public function selectTournament(Request $request)
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'player', 403);

        $validated = $request->validate([
            'tournament_id' => ['required', 'integer'],
        ]);

        $tournament = PlayerTournaments::selectable($user)->firstWhere('id', (int) $validated['tournament_id']);

        abort_unless($tournament, 403);

        session([PlayerTournaments::SESSION_KEY => $tournament->id]);

        $target = $request->input('redirect') === 'schedule' ? 'player.schedule' : 'player.teams.index';

        return redirect()
            ->route($target)
            ->with('success', 'Now viewing '.$tournament->name.'.');
    }

    /**
     * Read-only games, results, and standings for the selected tournament.
     */
    public function schedule()
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'player', 403);

        $tournaments = PlayerTournaments::selectable($user);
        $activeTournament = PlayerTournaments::current($user, $tournaments);
        $myTeam = $activeTournament ? PlayerTournaments::membership($user, $activeTournament) : null;

        $games = $activeTournament
            ? $activeTournament->games()->with(['homeTeam', 'awayTeam'])->orderBy('scheduled_at')->get()
            : collect();

        $standings = $activeTournament ? Standings::forTournament($activeTournament) : [];

        return view('player.schedule', compact('tournaments', 'activeTournament', 'myTeam', 'games', 'standings'));
    }

    public function requestToJoin(Team $team)
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'player', 403);

        if (! $team->tournament || ! $team->tournament->isManageable()) {
            return back()->with('error', 'This tournament is not accepting team requests.');
        }

        $existing = $user->joinedTeams()
            ->where('teams.id', $team->id)
            ->first();

        // An admin ruled this player out of this team (S4.7); the reason
        // itself stays between the admin and the team's manager.
        if ($existing && $existing->pivot->status === RosterRules::ADMIN_REJECTED) {
            return back()->with('error', 'You are not eligible for this team. An administrator removed you from its roster, so you cannot request to join it again. You may join a different team.');
        }

        if ($existing && $existing->pivot->status !== 'rejected') {
            return back()->with('error', 'You already have a request or membership with this team.');
        }

        // Teams whose manager has not applied (or was rejected) are not open
        // to players, even by a direct request (finding #5).
        if (! TournamentApplications::teamIsOpenToPlayers($team)) {
            return back()->with('error', 'This team is not accepting players yet.');
        }

        if ($blocker = RosterRules::joinBlocker($team, $user)) {
            return back()->with('error', $blocker);
        }

        DB::transaction(function () use ($user, $team) {
            $user->joinedTeams()->syncWithoutDetaching([
                $team->id => [
                    'status' => 'pending',
                    'updated_at' => now(),
                ],
            ]);

            DB::table('player_team')
                ->where('team_id', $team->id)
                ->where('player_id', $user->id)
                ->update([
                    'status' => 'pending',
                    'updated_at' => now(),
                ]);
        });

        SafeNotifier::send($team->manager, new PlayerJoinRequestSubmitted($team, $user));
        SafeNotifier::send($user, new PlayerJoinRequestReceived($team));

        return back()->with('success', 'Your request has been sent to the team manager.');
    }

    public function requests()
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'team_manager', 403);

        $teams = Team::where('user_id', $user->id)
            ->with([
                'tournament',
                'players' => function ($query) {
                    $query->where('player_team.status', 'pending')
                        ->orderBy('name');
                },
            ])
            ->orderBy('name')
            ->get();

        return view('manager.player-requests', compact('teams'));
    }

    public function approve(Team $team, $playerId)
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'team_manager', 403);
        abort_unless((int) $team->user_id === (int) $user->id, 403);

        // Lock the team row so concurrent approvals cannot overfill the roster,
        // then re-check every roster rule before assigning the player.
        $result = DB::transaction(function () use ($team, $playerId) {
            $lockedTeam = Team::whereKey($team->id)->lockForUpdate()->first();

            $player = $lockedTeam->players()
                ->where('users.id', $playerId)
                ->where('users.role', 'player')
                ->wherePivot('status', 'pending')
                ->first();

            if (! $player) {
                return ['error' => 'Pending player request not found.'];
            }

            if (! TournamentApplications::teamIsOpenToPlayers($lockedTeam)) {
                return ['error' => 'This team cannot take players until your tournament application is pending or approved.'];
            }

            if ($blocker = RosterRules::joinBlocker($lockedTeam, $player)) {
                return ['error' => $blocker];
            }

            $pivot = ['status' => 'approved', 'updated_at' => now()];

            // Approved through the replacement window: uses one slot (S4.8).
            if (! RosterRules::rosterIsEditable($lockedTeam)) {
                $pivot['is_replacement'] = true;
            }

            $lockedTeam->players()->updateExistingPivot($player->id, $pivot);

            return ['player' => $player];
        });

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        $player = $result['player'];

        SafeNotifier::send($player, new PlayerJoinRequestReviewed($team, 'approved'));

        return back()->with('success', $player->name.' has been approved.');
    }

    public function reject(Team $team, $playerId)
    {
        $user = auth()->user();

        abort_unless($user && $user->role === 'team_manager', 403);
        abort_unless((int) $team->user_id === (int) $user->id, 403);

        $player = $team->players()
            ->where('users.id', $playerId)
            ->where('users.role', 'player')
            ->wherePivot('status', 'pending')
            ->first();

        if (! $player) {
            return back()->with('error', 'Pending player request not found.');
        }

        // Rejecting only changes the request; roster membership is untouched.
        $team->players()->updateExistingPivot($player->id, [
            'status' => 'rejected',
            'updated_at' => now(),
        ]);

        SafeNotifier::send($player, new PlayerJoinRequestReviewed($team, 'rejected'));

        return back()->with('success', $player->name.'\'s request has been rejected.');
    }
}
