<?php

namespace Tests\Feature;

use App\Models\Bracket;
use App\Models\BracketMatch;
use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Models\User;
use App\Support\Brackets;
use App\Support\RosterRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Regression tests for Sprint 4 audit findings #1–#6 and #10.
 */
class Sprint4RemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private Tournament $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['brgyhoops.roster.min_players' => 3, 'brgyhoops.roster.max_players' => 4]);

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);

        $this->tournament = Tournament::create([
            'name' => 'Fix Cup',
            'type' => 'inter_barangay',
            'tournament_format' => 'single_elimination',
            'finals_format' => 'single_game',
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);
        $this->tournament->users()->attach($this->manager->id);
    }

    private function team(string $status = 'approved', int $players = 3, string $name = null): array
    {
        $team = new Team();
        $team->forceFill([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->manager->id,
            'name' => $name ?? 'Team ' . uniqid(),
            'application_status' => $status,
        ])->save();

        return [$team, $this->fillRoster($team, $players)];
    }

    private function rejectPlayer(Team $team, User $player): void
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $player->id]), ['rejection_reason' => 'Ineligible'])
            ->assertSessionHas('success');
    }

    /*
    | #1 Deadline timezone
    */

    public function test_deadline_is_entered_in_manila_time_and_stored_in_utc(): void
    {
        $this->travelTo('2026-11-10 00:00:00'); // 08:00 in Manila
        [$team] = $this->team('pending');

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => '2026-11-12T17:00'])
            ->assertSessionHas('success');

        $stored = $team->fresh()->replacement_deadline;
        $this->assertSame('2026-11-12 09:00:00', $stored->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-12 17:00', RosterRules::localDeadline($team->fresh())->format('Y-m-d H:i'));

        // The edit form shows the local value back.
        $this->actingAs($this->admin)->get(route('admin.team-applications.index'))
            ->assertSee('value="2026-11-12T17:00"', false);
    }

    public function test_replacement_window_closes_at_the_local_deadline(): void
    {
        [$team, $roster] = $this->team('pending');
        $this->rejectPlayer($team, $roster->first());

        $this->travelTo('2026-11-10 00:00:00');
        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => '2026-11-12T17:00']);

        // Exactly 17:00:00 Manila (09:00:00 UTC): still open (inclusive boundary).
        $this->travelTo('2026-11-12 09:00:00');
        $this->assertTrue(RosterRules::replacementWindowOpen($team->fresh()));

        // 17:00:01 Manila: closed, and direct requests are refused.
        $this->travelTo('2026-11-12 09:00:01');
        $this->assertFalse(RosterRules::replacementWindowOpen($team->fresh()));
        $late = User::factory()->create(['role' => 'player']);
        $this->actingAs($late)->post(route('player.teams.request', $team))->assertSessionHas('error');
    }

    public function test_past_local_deadline_is_refused(): void
    {
        $this->travelTo('2026-11-10 10:00:00'); // 18:00 Manila
        [$team] = $this->team('pending');

        // 17:00 Manila today is already past even though 17:00 UTC is not.
        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => '2026-11-10T17:00'])
            ->assertSessionHasErrors('replacement_deadline');

        $this->assertNull($team->fresh()->replacement_deadline);
    }

    /*
    | #2 Bracket progression
    */

    private function fourTeamBracket(): array
    {
        $teams = collect(range(1, 4))->map(fn ($i) => $this->team('approved', 3, "Seed {$i}")[0]);
        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $this->tournament))->assertSessionHas('success');

        $matches = BracketMatch::orderBy('round')->orderBy('position')->get();

        return [$teams, $matches->where('round', 1)->values(), $matches->firstWhere('round', 2)];
    }

    private function game(int $home, int $away, ?int $homeScore = null, ?int $awayScore = null): Game
    {
        return Game::create([
            'tournament_id' => $this->tournament->id, 'home_team_id' => $home, 'away_team_id' => $away,
            'scheduled_at' => now()->addDay(), 'home_score' => $homeScore, 'away_score' => $awayScore,
            'status' => $homeScore === null ? 'scheduled' : 'completed',
        ]);
    }

    public function test_correcting_an_earlier_result_unlinks_the_stale_final_game(): void
    {
        [, $semis, $final] = $this->fourTeamBracket();
        [$s1, $s2] = [$semis[0], $semis[1]];

        $g1 = $this->game($s1->home_team_id, $s1->away_team_id, 80, 70);
        $this->game($s2->home_team_id, $s2->away_team_id, 80, 70);

        // Final scheduled between the two semifinal winners.
        $staleFinal = $this->game($s1->home_team_id, $s2->home_team_id);
        $this->assertSame($final->id, $staleFinal->fresh()->bracket_match_id);

        // Correct semifinal 1: the away team actually won.
        $g1->update(['home_score' => 60]);

        $final->refresh();
        $this->assertContains($s1->away_team_id, [$final->home_team_id, $final->away_team_id]);
        $this->assertNull($staleFinal->fresh()->bracket_match_id, 'The stale final game must be unlinked.');

        // The correct final can now be linked and decided.
        $realFinal = $this->game($s1->away_team_id, $s2->home_team_id, 90, 85);
        $this->assertSame($final->id, $realFinal->fresh()->bracket_match_id);
        $this->assertSame($s1->away_team_id, $final->fresh()->winner_team_id);
        $this->assertNotNull($staleFinal->fresh(), 'Games are never deleted.');
    }

    public function test_reverting_a_correction_relinks_the_matching_game(): void
    {
        [, $semis, $final] = $this->fourTeamBracket();
        [$s1, $s2] = [$semis[0], $semis[1]];

        $g1 = $this->game($s1->home_team_id, $s1->away_team_id, 80, 70);
        $this->game($s2->home_team_id, $s2->away_team_id, 80, 70);
        $finalGame = $this->game($s1->home_team_id, $s2->home_team_id);

        $g1->update(['home_score' => 60]);
        $this->assertNull($finalGame->fresh()->bracket_match_id);

        $g1->update(['home_score' => 80]);
        $this->assertSame($final->id, $finalGame->fresh()->bracket_match_id);
    }

    public function test_editing_a_linked_games_teams_moves_it_to_the_right_fixture(): void
    {
        [, $semis] = $this->fourTeamBracket();
        [$s1, $s2] = [$semis[0], $semis[1]];

        $game = $this->game($s1->home_team_id, $s1->away_team_id);
        $this->assertSame($s1->id, $game->fresh()->bracket_match_id);

        // The admin realises it was actually semifinal 2.
        $game->update(['home_team_id' => $s2->home_team_id, 'away_team_id' => $s2->away_team_id, 'home_score' => 75, 'away_score' => 70, 'status' => 'completed']);

        $this->assertSame($s2->id, $game->fresh()->bracket_match_id);
        $this->assertNull($s1->fresh()->winner_team_id);
        $this->assertSame($s2->home_team_id, $s2->fresh()->winner_team_id);

        // An edit to teams with no fixture leaves the game unlinked, not stuck.
        $game->update(['home_team_id' => $s1->home_team_id, 'away_team_id' => $s2->home_team_id]);
        $this->assertNull($game->fresh()->bracket_match_id);
        $this->assertNull($s2->fresh()->winner_team_id);
    }

    /*
    | #3 Regeneration without self-referencing cascades
    */

    public function test_regeneration_deletes_old_fixtures_explicitly_and_keeps_games(): void
    {
        [, $semis] = $this->fourTeamBracket();
        $game = $this->game($semis[0]->home_team_id, $semis[0]->away_team_id, 70, 60);
        $oldIds = BracketMatch::pluck('id');

        // Same second as the game: exclusion is by game identity, not time.
        $this->freezeTime();

        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $this->tournament), [
            'confirm_regenerate' => 1, 'override_started' => 1, 'confirm_name' => 'Fix Cup',
        ])->assertSessionHas('success');

        $this->assertSame(0, BracketMatch::whereKey($oldIds)->count());
        $this->assertSame(1, Bracket::count());
        $this->assertNotNull($game->fresh());
        $this->assertNull($game->fresh()->bracket_match_id);
        $this->assertSame(70, (int) $game->fresh()->home_score);

        // The kept game is not pulled into the new draw, even when edited.
        $game->update(['venue' => 'Gym']);
        $this->assertNull($game->fresh()->bracket_match_id);
        $this->assertTrue(BracketMatch::whereNotNull('winner_team_id')->where('is_bye', false)->doesntExist());
    }

    public function test_old_and_new_games_in_the_same_second_are_told_apart_by_identity(): void
    {
        $this->freezeTime();

        [, $semis] = $this->fourTeamBracket();
        $s1 = $semis[0];

        // An old game for semifinal 1's pairing is played, then the bracket is
        // regenerated with the override — all within the same second.
        $old = $this->game($s1->home_team_id, $s1->away_team_id, 70, 60);

        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $this->tournament), [
            'confirm_regenerate' => 1, 'override_started' => 1, 'confirm_name' => 'Fix Cup',
        ])->assertSessionHas('success');

        $bracket = Bracket::sole();
        $this->assertSame((int) $old->id, (int) $bracket->pre_draw_max_game_id);
        $this->assertNull($old->fresh()->bracket_match_id);

        // Pick any real fixture of the new draw and play it — still the same second.
        $fixture = BracketMatch::where('bracket_id', $bracket->id)->where('round', 1)->where('is_bye', false)->first();
        $new = $this->game($fixture->home_team_id, $fixture->away_team_id, 88, 80);

        $this->assertSame($fixture->id, $new->fresh()->bracket_match_id, 'A game created for the new draw links.');
        $this->assertSame($fixture->home_team_id, $fixture->fresh()->winner_team_id);

        // The old game never links, even when edited or when its pairing
        // matches an open fixture of the new draw.
        $old->update(['home_team_id' => $fixture->home_team_id, 'away_team_id' => $fixture->away_team_id, 'venue' => 'Edited']);
        $this->assertNull($old->fresh()->bracket_match_id);
        $this->assertSame(70, (int) $old->fresh()->home_score, 'Played results are preserved.');
    }

    public function test_new_draw_games_still_recompute_on_edit_and_delete_after_regeneration(): void
    {
        $this->freezeTime();

        [, $semis] = $this->fourTeamBracket();
        $this->game($semis[0]->home_team_id, $semis[0]->away_team_id, 70, 60);

        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $this->tournament), [
            'confirm_regenerate' => 1, 'override_started' => 1, 'confirm_name' => 'Fix Cup',
        ])->assertSessionHas('success');

        $fixture = BracketMatch::where('round', 1)->where('is_bye', false)->first();
        $game = $this->game($fixture->home_team_id, $fixture->away_team_id, 90, 80);
        $this->assertSame($fixture->home_team_id, $fixture->fresh()->winner_team_id);

        $game->update(['home_score' => 70]);
        $this->assertSame($fixture->away_team_id, $fixture->fresh()->winner_team_id);

        $game->delete();
        $this->assertNull($fixture->fresh()->winner_team_id);
    }

    public function test_first_draw_excludes_games_scheduled_before_it(): void
    {
        $this->freezeTime();

        $teams = collect(range(1, 2))->map(fn ($i) => $this->team('approved', 3, "Pair {$i}")[0]);
        $early = $this->game($teams[0]->id, $teams[1]->id, 60, 50);

        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $this->tournament))->assertSessionHas('success');

        $final = BracketMatch::sole();
        $this->assertNull($early->fresh()->bracket_match_id);
        $this->assertNull($final->winner_team_id);

        $real = $this->game($teams[0]->id, $teams[1]->id, 50, 60);
        $this->assertSame($final->id, $real->fresh()->bracket_match_id);
        $this->assertSame($teams[1]->id, $final->fresh()->winner_team_id);
    }

    /*
    | #4 Approved team below the minimum after a player rejection
    */

    public function test_approved_team_below_minimum_is_flagged_not_rejected(): void
    {
        [$team, $roster] = $this->team('approved', 3);
        [$other] = $this->team('approved', 3);

        $this->rejectPlayer($team, $roster->first());

        $team->refresh();
        $this->assertSame('approved', $team->application_status);
        $this->assertNotEmpty(RosterRules::reviewProblems($team));

        $this->actingAs($this->admin)->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Roster needs admin review');

        // Not schedulable for new games...
        $this->actingAs($this->admin)->post(route('tournaments.select', $this->tournament));
        $this->actingAs($this->admin)->post(route('games.store'), [
            'tournament_id' => $this->tournament->id, 'home_team_id' => $team->id, 'away_team_id' => $other->id,
            'scheduled_at' => now()->addDays(2)->format('Y-m-d H:i'), 'status' => 'scheduled',
        ])->assertSessionHasErrors('home_team_id');

        // ...and left out of a bracket draw.
        $this->assertFalse(Brackets::eligibleTeams($this->tournament)->contains('id', $team->id));
        $this->assertTrue(Brackets::eligibleTeams($this->tournament)->contains('id', $other->id));
    }

    public function test_admin_can_reject_a_flagged_approved_team_but_not_a_compliant_one(): void
    {
        [$flagged, $roster] = $this->team('approved', 3);
        [$compliant] = $this->team('approved', 3);
        $this->rejectPlayer($flagged, $roster->first());

        $this->actingAs($this->admin)->patch(route('admin.team-applications.reject', $compliant), ['admin_review_note' => 'x'])
            ->assertSessionHas('error');
        $this->assertSame('approved', $compliant->fresh()->application_status);

        $this->actingAs($this->admin)->patch(route('admin.team-applications.reject', $flagged), ['admin_review_note' => 'Roster too small'])
            ->assertSessionHas('success');
        $this->assertSame('rejected', $flagged->fresh()->application_status);
    }

    public function test_replacing_the_player_clears_the_flag(): void
    {
        [$team, $roster] = $this->team('approved', 3);
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $replacement = User::factory()->create(['role' => 'player']);
        $this->actingAs($replacement)->post(route('player.teams.request', $team))->assertSessionHas('success');
        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $replacement->id]))
            ->assertSessionHas('success');

        $this->assertSame([], RosterRules::reviewProblems($team->fresh()));
    }

    /*
    | #6 Replacement slots
    */

    public function test_replacements_are_limited_to_the_number_rejected(): void
    {
        [$team, $roster] = $this->team('approved', 3);
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $this->assertSame(1, RosterRules::replacementSlotsRemaining($team->fresh()));

        [$a, $b] = User::factory()->count(2)->create(['role' => 'player'])->all();
        $this->actingAs($a)->post(route('player.teams.request', $team))->assertSessionHas('success');
        $this->actingAs($b)->post(route('player.teams.request', $team))->assertSessionHas('success');

        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $a->id]))
            ->assertSessionHas('success');

        // A second, unrelated player cannot be added through the window.
        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $b->id]))
            ->assertSessionHas('error');

        $this->assertSame(3, RosterRules::rosterCount($team));
        $this->assertSame(0, RosterRules::replacementSlotsRemaining($team->fresh()));
    }

    public function test_two_rejections_give_two_slots(): void
    {
        [$team, $roster] = $this->team('pending', 4);
        $this->rejectPlayer($team, $roster[0]);
        $this->rejectPlayer($team, $roster[1]);

        $this->assertSame(2, RosterRules::replacementSlotsRemaining($team->fresh()));
    }

    /*
    | #5 Orphaned pre-application teams
    */

    private function openTournament(): Tournament
    {
        return Tournament::create([
            'name' => 'Open Later', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);
    }

    public function test_team_of_a_rejected_manager_is_hidden_from_players(): void
    {
        $open = $this->openTournament();
        $rejected = User::factory()->create(['role' => 'team_manager']);
        $team = $this->giveTeam($rejected, $open);
        $application = $open->applications()->create(['user_id' => $rejected->id]);

        $player = User::factory()->create(['role' => 'player']);
        $this->actingAs($player)->post(route('player.tournaments.select'), ['tournament_id' => $open->id]);
        $this->actingAs($player)->get(route('player.teams.index'))->assertSee($team->name);

        $this->actingAs($this->admin)->patch(route('admin.tournament-applications.reject', $application), ['admin_review_note' => 'No']);

        $this->actingAs($player)->get(route('player.teams.index'))->assertDontSee($team->name);
        $this->actingAs($player)->post(route('player.teams.request', $team))->assertSessionHas('error', 'This team is not accepting players yet.');
    }

    public function test_manager_can_delete_an_unused_pre_application_team(): void
    {
        $open = $this->openTournament();
        $team = $this->giveTeam($this->manager, $open);

        $this->actingAs($this->manager)->get(route('manager.open-tournaments.show', $open))
            ->assertSee(route('manager.open-tournaments.team.destroy', [$open, $team]), false);

        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))
            ->assertSessionHas('success');

        $this->assertNull($team->fresh());
    }

    public function test_rejected_manager_can_clean_up_their_team(): void
    {
        $open = $this->openTournament();
        $team = $this->giveTeam($this->manager, $open);
        $application = $open->applications()->create(['user_id' => $this->manager->id]);
        $this->actingAs($this->admin)->patch(route('admin.tournament-applications.reject', $application), ['admin_review_note' => 'No']);

        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))
            ->assertSessionHas('success');
        $this->assertNull($team->fresh());
        $this->assertSame('rejected', TournamentApplication::sole()->status, 'Application history is kept.');
    }

    public function test_team_deletion_is_refused_when_records_depend_on_it(): void
    {
        $open = $this->openTournament();

        // Pending application.
        $team = $this->giveTeam($this->manager, $open);
        $open->applications()->create(['user_id' => $this->manager->id]);
        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertSessionHas('error');
        $this->assertNotNull($team->fresh());
        TournamentApplication::query()->delete();

        // Players have requested to join.
        $player = User::factory()->create(['role' => 'player']);
        $team->players()->attach($player->id, ['status' => 'pending']);
        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertSessionHas('error');
        $team->players()->detach();

        // Submitted.
        $team->forceFill(['application_status' => 'pending'])->save();
        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertSessionHas('error');

        $this->assertNotNull($team->fresh());
    }

    public function test_team_deletion_is_refused_for_other_users(): void
    {
        $open = $this->openTournament();
        $team = $this->giveTeam($this->manager, $open);
        $other = User::factory()->create(['role' => 'team_manager']);

        $this->actingAs($other)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'player']))->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertForbidden();
        $this->actingAs($this->admin)->delete(route('manager.open-tournaments.team.destroy', [$open, $team]))->assertForbidden();

        // A mismatched tournament in the URL is not found.
        $this->actingAs($this->manager)->delete(route('manager.open-tournaments.team.destroy', [$this->tournament, $team]))->assertNotFound();

        $this->assertNotNull($team->fresh());
    }
}
