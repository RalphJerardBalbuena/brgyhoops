<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Models\User;
use App\Support\RosterRules;
use App\Support\TournamentApplications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * S4.5 team before application, S4.6 admin player list, S4.7 individual
 * player rejection, S4.8 replacement deadline.
 */
class TeamRegistrationReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $other;
    private Tournament $open;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['brgyhoops.roster.min_players' => 3, 'brgyhoops.roster.max_players' => 4]);

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager', 'name' => 'Mia Manager']);
        $this->other = User::factory()->create(['role' => 'team_manager', 'name' => 'Otto Other']);

        $this->open = Tournament::create([
            'name' => 'Open Cup',
            'type' => 'inter_barangay',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);
    }

    private function submittedTeam(int $players = 3, string $status = 'pending'): array
    {
        $team = $this->giveTeam($this->manager, $this->open);
        $team->forceFill(['application_status' => $status, 'applied_at' => now()])->save();
        // A submitted team's manager takes part in the tournament.
        $this->open->users()->syncWithoutDetaching([$this->manager->id]);
        $roster = $this->fillRoster($team, $players);

        return [$team, $roster];
    }

    /*
    | S4.5
    */

    public function test_manager_without_a_team_cannot_apply(): void
    {
        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.apply', $this->open))
            ->assertSessionHas('error', TournamentApplications::NO_TEAM);

        $this->assertDatabaseCount('tournament_applications', 0);
    }

    public function test_another_managers_team_does_not_count(): void
    {
        $this->giveTeam($this->other, $this->open);

        $this->assertSame([TournamentApplications::NO_TEAM], TournamentApplications::submissionProblems($this->manager, $this->open));
    }

    public function test_team_in_another_tournament_does_not_count(): void
    {
        $elsewhere = Tournament::create(['name' => 'Elsewhere', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addYear()->toDateString(), 'end_date' => Tournament::today()->addYear()->addWeek()->toDateString()]);
        $this->giveTeam($this->manager, $elsewhere);

        $this->assertSame([TournamentApplications::NO_TEAM], TournamentApplications::submissionProblems($this->manager, $this->open));
    }

    public function test_manager_creates_team_then_applies(): void
    {
        $this->actingAs($this->manager)
            ->get(route('manager.open-tournaments.show', $this->open))
            ->assertOk()
            ->assertSee('action="' . route('manager.open-tournaments.team.store', $this->open) . '"', false);

        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.team.store', $this->open), [
                'name' => 'Mia Mavericks',
                // Ignored: ownership and tournament come from the session and route.
                'user_id' => $this->other->id,
                'tournament_id' => 999,
            ])
            ->assertSessionHas('success');

        $team = Team::sole();
        $this->assertSame($this->manager->id, $team->user_id);
        $this->assertSame($this->open->id, $team->tournament_id);
        $this->assertSame('draft', $team->application_status);

        // No workspace access from creating a team.
        $this->assertDatabaseCount('tournament_user', 0);

        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.apply', $this->open))
            ->assertSessionHas('success');

        $this->assertSame('pending', TournamentApplication::sole()->status);

        // Duplicate application still refused.
        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.apply', $this->open))
            ->assertSessionHas('error', TournamentApplications::DUPLICATE);
        $this->assertDatabaseCount('tournament_applications', 1);
    }

    public function test_team_creation_is_validated_and_limited_to_one(): void
    {
        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.team.store', $this->open), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->giveTeam($this->other, $this->open)->forceFill(['name' => 'Taken'])->save();
        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.team.store', $this->open), ['name' => 'Taken'])
            ->assertSessionHasErrors('name');

        $this->actingAs($this->manager)->post(route('manager.open-tournaments.team.store', $this->open), ['name' => 'First']);
        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.team.store', $this->open), ['name' => 'Second'])
            ->assertSessionHas('error');

        $this->assertSame(1, Team::where('user_id', $this->manager->id)->count());
    }

    public function test_team_creation_requires_an_open_tournament_and_manager_role(): void
    {
        $this->post(route('manager.open-tournaments.team.store', $this->open), ['name' => 'Guest'])
            ->assertRedirect('/login');

        $started = Tournament::create(['name' => 'Started', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->subDay()->toDateString(), 'end_date' => Tournament::today()->addWeek()->toDateString()]);

        $this->actingAs($this->manager)
            ->post(route('manager.open-tournaments.team.store', $started), ['name' => 'Late'])
            ->assertNotFound();

        $player = User::factory()->create(['role' => 'player']);
        $this->actingAs($player)
            ->post(route('manager.open-tournaments.team.store', $this->open), ['name' => 'Sneaky'])
            ->assertForbidden();

        $this->assertDatabaseCount('teams', 0);
    }

    public function test_players_can_join_only_once_the_manager_has_applied(): void
    {
        $team = $this->giveTeam($this->manager, $this->open);
        $player = User::factory()->create(['role' => 'player']);

        // Finding #5: a pre-application team is hidden and refuses direct requests.
        $this->actingAs($player)->get(route('player.teams.index'))->assertOk()->assertDontSee($team->name);
        $this->actingAs($player)->post(route('player.teams.request', $team))->assertSessionHas('error', 'This team is not accepting players yet.');
        $this->assertDatabaseCount('player_team', 0);

        $this->actingAs($this->manager)->post(route('manager.open-tournaments.apply', $this->open))->assertSessionHas('success');

        $this->actingAs($player)->get(route('player.teams.index'))->assertOk()->assertSee($team->name);
        $this->actingAs($player)->post(route('player.teams.request', $team))->assertSessionHas('success');
        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $player->id]))
            ->assertSessionHas('success');
    }

    /*
    | S4.6
    */

    public function test_admin_sees_every_submitted_player_and_status(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $pending = User::factory()->create(['role' => 'player', 'name' => 'Pending Pete', 'birthdate' => '2000-01-01']);
        $declined = User::factory()->create(['role' => 'player', 'name' => 'Declined Dan']);
        $team->players()->attach($pending->id, ['status' => 'pending']);
        $team->players()->attach($declined->id, ['status' => 'rejected']);

        $this->actingAs($this->admin)
            ->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Submitted players (5)')
            ->assertSee($roster->first()->name)
            ->assertSee('Pending Pete')
            ->assertSee('Awaiting manager')
            ->assertSee('Declined Dan')
            ->assertSee('Declined by manager');

        // Also on the manager application review, before deciding.
        $this->open->applications()->create(['user_id' => $this->manager->id]);
        $this->actingAs($this->admin)
            ->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee($team->name)
            ->assertSee('Pending Pete');
    }

    public function test_admin_application_review_flags_a_manager_without_team(): void
    {
        // A pre-Sprint-4 pending application without a team stays reviewable.
        $this->open->applications()->create(['user_id' => $this->manager->id]);

        $this->actingAs($this->admin)
            ->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('This manager has no team in this tournament yet.');
    }

    public function test_player_review_screens_are_admin_only(): void
    {
        $this->submittedTeam();
        $this->get(route('admin.team-applications.index'))->assertRedirect('/login');

        $this->actingAs($this->manager)->get(route('admin.team-applications.index'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('admin.tournament-applications.index'))->assertForbidden();
    }

    /*
    | S4.7
    */

    public function test_admin_rejects_one_player_without_rejecting_the_team(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $player = $roster->first();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $player->id]), [
                'rejection_reason' => 'Not a resident of the barangay.',
            ])
            ->assertSessionHas('success');

        $this->assertSame('pending', $team->fresh()->application_status);
        $this->assertDatabaseHas('player_team', [
            'team_id' => $team->id,
            'player_id' => $player->id,
            'status' => RosterRules::ADMIN_REJECTED,
            'rejection_reason' => 'Not a resident of the barangay.',
            'rejected_by' => $this->admin->id,
        ]);
        $this->assertNotNull($team->submittedPlayers()->where('users.id', $player->id)->first()->pivot->rejected_at);
        $this->assertSame(2, RosterRules::rosterCount($team));

        // The other players are untouched.
        $this->assertSame(2, $team->roster()->count());

        // The manager sees the reason.
        $this->actingAs($this->manager)->post(route('tournaments.select', $this->open));
        $this->open->users()->syncWithoutDetaching([$this->manager->id]);
        $this->actingAs($this->manager)->post(route('tournaments.select', $this->open));
        $this->actingAs($this->manager)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertSee('Players rejected by the admin')
            ->assertSee('Not a resident of the barangay.');
    }

    public function test_player_rejection_requires_a_reason(): void
    {
        [$team, $roster] = $this->submittedTeam();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $roster->first()->id]), ['rejection_reason' => ''])
            ->assertSessionHasErrors('rejection_reason');

        $this->assertSame(3, RosterRules::rosterCount($team));
    }

    public function test_player_rejection_is_admin_only_and_scoped_to_the_team(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $stranger = User::factory()->create(['role' => 'player']);

        $this->actingAs($this->manager)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $roster->first()->id]), ['rejection_reason' => 'x'])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $stranger->id]), ['rejection_reason' => 'x'])
            ->assertSessionHas('error');

        $draft = $this->giveTeam($this->other, $this->open);
        $draftPlayers = $this->fillRoster($draft, 1);
        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $draft->id, 'playerId' => $draftPlayers->first()->id]), ['rejection_reason' => 'x'])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('player_team', ['status' => RosterRules::ADMIN_REJECTED]);
    }

    public function test_admin_rejected_player_cannot_re_request_the_same_team(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $player = $roster->first();
        $this->rejectPlayer($team, $player);
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $this->actingAs($player)->post(route('player.teams.request', $team))->assertSessionHas('error');

        $this->assertDatabaseHas('player_team', ['player_id' => $player->id, 'status' => RosterRules::ADMIN_REJECTED, 'rejection_reason' => 'Ineligible']);
    }

    private function rejectPlayer(Team $team, User $player): void
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $player->id]), ['rejection_reason' => 'Ineligible'])
            ->assertSessionHas('success');
    }

    /*
    | S4.8
    */

    public function test_admin_sets_a_future_replacement_deadline(): void
    {
        [$team] = $this->submittedTeam();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => now()->subHour()->format('Y-m-d H:i')])
            ->assertSessionHasErrors('replacement_deadline');

        $this->actingAs($this->manager)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => now()->addDays(3)->format('Y-m-d H:i')])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.replacement-deadline', $team), ['replacement_deadline' => now()->addDays(3)->format('Y-m-d H:i')])
            ->assertSessionHas('success');

        $this->assertTrue($team->fresh()->replacement_deadline->isFuture());
    }

    public function test_manager_replaces_a_rejected_player_before_the_deadline(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $replacement = User::factory()->create(['role' => 'player']);

        // The team is listed for players while its window is open.
        $this->actingAs($replacement)->get(route('player.teams.index'))->assertOk()->assertSee($team->name);

        $this->actingAs($replacement)->post(route('player.teams.request', $team))->assertSessionHas('success');
        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $replacement->id]))
            ->assertSessionHas('success');

        $this->assertSame(3, RosterRules::rosterCount($team));
        $this->assertSame('pending', $team->fresh()->application_status);
        // History is kept.
        $this->assertDatabaseHas('player_team', ['player_id' => $roster->first()->id, 'status' => RosterRules::ADMIN_REJECTED]);
    }

    public function test_replacements_cannot_exceed_the_roster_maximum(): void
    {
        [$team, $roster] = $this->submittedTeam(4);
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $first = User::factory()->create(['role' => 'player']);
        // As the manager's approval in the window records it.
        $team->players()->attach($first->id, ['status' => 'approved', 'is_replacement' => true]);

        // The single replacement slot is used (finding #6).
        $extra = User::factory()->create(['role' => 'player']);
        $this->assertStringContainsString('replacement slot', RosterRules::joinBlocker($team->fresh(), $extra));
    }

    public function test_replacements_still_respect_the_maximum_when_slots_remain(): void
    {
        // A full roster of 4 (the max here); the admin rejects a player who
        // was only requesting, so a slot exists but the roster is still full.
        [$team] = $this->submittedTeam(4);
        $requester = User::factory()->create(['role' => 'player']);
        $team->players()->attach($requester->id, ['status' => 'pending']);
        $this->rejectPlayer($team, $requester);
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $this->assertSame(1, RosterRules::replacementSlotsRemaining($team->fresh()));
        $this->assertStringContainsString('full', RosterRules::joinBlocker($team->fresh(), User::factory()->create(['role' => 'player'])));
    }

    public function test_replacements_respect_age_eligibility(): void
    {
        $this->open->update(['age_category' => 'junior', 'min_age' => 13, 'max_age' => 17]);
        [$team, $roster] = $this->submittedTeam();
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->addDay()])->save();

        $tooOld = User::factory()->create(['role' => 'player', 'birthdate' => $this->open->start_date->copy()->subYears(30)]);

        $this->actingAs($tooOld)->post(route('player.teams.request', $team))->assertSessionHas('error');
    }

    public function test_no_replacements_after_the_deadline_and_team_is_flagged_not_rejected(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $this->rejectPlayer($team, $roster->first());
        $team->forceFill(['replacement_deadline' => now()->subMinute()])->save();

        $late = User::factory()->create(['role' => 'player']);
        $this->actingAs($late)->post(route('player.teams.request', $team))->assertSessionHas('error');

        $this->assertSame('pending', $team->fresh()->application_status);
        $this->assertNotEmpty(RosterRules::postDeadlineProblems($team->fresh()));

        $this->actingAs($this->admin)
            ->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Needs admin review');
    }

    public function test_compliant_roster_is_not_flagged_after_the_deadline(): void
    {
        [$team] = $this->submittedTeam(3);
        $team->forceFill(['replacement_deadline' => now()->subMinute()])->save();

        $this->assertSame([], RosterRules::postDeadlineProblems($team->fresh()));
    }

    public function test_no_replacement_window_without_a_deadline(): void
    {
        [$team, $roster] = $this->submittedTeam();
        $this->rejectPlayer($team, $roster->first());

        $this->assertFalse(RosterRules::replacementWindowOpen($team->fresh()));
        $this->assertNotNull(RosterRules::joinBlocker($team->fresh(), User::factory()->create(['role' => 'player'])));
    }
}
