<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Support\RosterRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * S4.1 age categories and eligibility, S4.4 rules, S4.2 roster limits.
 */
class TournamentEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Junior Cup',
            'type' => 'inter_barangay',
            ...$this->formatFields(),
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
            'age_category' => 'junior',
            'min_age' => 13,
            'max_age' => 17,
            'rules' => "No dunking.\nBring IDs.",
        ], $overrides);
    }

    private function tournament(array $attributes = []): Tournament
    {
        return Tournament::create(array_merge([
            'name' => 'Junior Cup',
            'type' => 'inter_barangay',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
            'age_category' => 'junior',
            'min_age' => 13,
            'max_age' => 17,
        ], $attributes));
    }

    private function team(Tournament $tournament, string $status = 'draft'): Team
    {
        $team = new Team();
        $team->forceFill([
            'tournament_id' => $tournament->id,
            'user_id' => $this->manager->id,
            'name' => 'Eligible Eagles',
            'application_status' => $status,
        ])->save();

        // The manager takes part, so the team is open to players (finding #5).
        $tournament->users()->syncWithoutDetaching([$this->manager->id]);

        return $team;
    }

    /** A player whose age on the tournament start date is $age. */
    private function playerAged(Tournament $tournament, ?int $age): User
    {
        return User::factory()->create([
            'role' => 'player',
            'birthdate' => $age === null ? null : $tournament->start_date->copy()->subYears($age)->subDays(10),
        ]);
    }

    public function test_admin_can_save_category_age_range_and_rules(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload())
            ->assertRedirect(route('admin.tournaments.index'));

        $tournament = Tournament::firstOrFail();
        $this->assertSame('junior', $tournament->age_category);
        $this->assertSame(13, $tournament->min_age);
        $this->assertSame(17, $tournament->max_age);
        $this->assertSame("No dunking.\nBring IDs.", $tournament->rules);
        $this->assertSame('Junior', $tournament->ageCategoryLabel());
        $this->assertSame('Ages 13–17', $tournament->ageRequirementLabel());
    }

    public function test_admin_can_edit_rules_and_age_range(): void
    {
        $tournament = $this->tournament();

        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload([
                'age_category' => 'senior', 'min_age' => 35, 'max_age' => 60, 'rules' => 'Updated rules',
            ]))
            ->assertRedirect(route('admin.tournaments.index'));

        $tournament->refresh();
        $this->assertSame('senior', $tournament->age_category);
        $this->assertSame(35, $tournament->min_age);
        $this->assertSame('Updated rules', $tournament->rules);
    }

    public function test_age_range_is_validated(): void
    {
        $cases = [
            ['min_age' => 18, 'max_age' => 12],
            ['age_category' => 'toddler'],
            ['min_age' => null],
            ['max_age' => 'abc'],
            ['min_age' => 0],
        ];

        foreach ($cases as $overrides) {
            $this->actingAs($this->admin)
                ->post(route('admin.tournaments.store'), $this->payload($overrides))
                ->assertSessionHasErrors();
        }

        $this->assertSame(0, Tournament::count());
    }

    public function test_tournament_without_category_stays_unrestricted(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload([
                'age_category' => '', 'min_age' => '', 'max_age' => '',
            ]))
            ->assertRedirect(route('admin.tournaments.index'));

        $tournament = Tournament::firstOrFail();
        $this->assertFalse($tournament->hasAgeLimit());
        $this->assertNull($tournament->ageEligibilityProblem(User::factory()->create(['role' => 'player'])));
    }

    public function test_omitting_eligibility_fields_on_update_keeps_them(): void
    {
        $tournament = $this->tournament(['rules' => 'Keep me']);

        $payload = $this->payload();
        unset($payload['age_category'], $payload['min_age'], $payload['max_age'], $payload['rules']);

        $this->actingAs($this->admin)->put(route('admin.tournaments.update', $tournament), $payload);

        $tournament->refresh();
        $this->assertSame('junior', $tournament->age_category);
        $this->assertSame('Keep me', $tournament->rules);
    }

    public function test_non_admins_cannot_change_eligibility(): void
    {
        $tournament = $this->tournament();

        $this->actingAs($this->manager)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['min_age' => 1, 'max_age' => 99]))
            ->assertForbidden();

        $this->assertSame(13, $tournament->fresh()->min_age);
    }

    public function test_age_is_counted_on_the_tournament_start_date(): void
    {
        $tournament = $this->tournament();

        $this->assertNull($tournament->ageEligibilityProblem($this->playerAged($tournament, 13)));
        $this->assertNull($tournament->ageEligibilityProblem($this->playerAged($tournament, 17)));
        // Finding #9: ineligible, with a general message that hides the exact age.
        foreach ([12 => 'is 12', 18 => 'is 18'] as $age => $disclosed) {
            $problem = $tournament->ageEligibilityProblem($this->playerAged($tournament, $age));
            $this->assertStringContainsString('does not meet this tournament\'s age requirement (Ages 13–17', $problem);
            $this->assertStringNotContainsString($disclosed, $problem);
            $this->assertStringNotContainsString((string) $age . ' ', $problem);
        }

        // Turns 13 exactly on the start date: eligible.
        $birthday = User::factory()->create(['role' => 'player', 'birthdate' => $tournament->start_date->copy()->subYears(13)]);
        $this->assertNull($tournament->ageEligibilityProblem($birthday));

        // Turns 13 the day after the start date: still 12.
        $dayLate = User::factory()->create(['role' => 'player', 'birthdate' => $tournament->start_date->copy()->subYears(13)->addDay()]);
        $this->assertNotNull($tournament->ageEligibilityProblem($dayLate));
    }

    public function test_ineligible_or_undated_player_cannot_request_to_join(): void
    {
        $tournament = $this->tournament();
        $team = $this->team($tournament);

        foreach ([$this->playerAged($tournament, 20), $this->playerAged($tournament, null)] as $player) {
            $this->actingAs($player)
                ->post(route('player.teams.request', $team))
                ->assertSessionHas('error');

            $this->assertDatabaseMissing('player_team', ['team_id' => $team->id, 'player_id' => $player->id]);
        }

        $eligible = $this->playerAged($tournament, 15);
        $this->actingAs($eligible)->post(route('player.teams.request', $team))->assertSessionHas('success');
    }

    public function test_manager_cannot_approve_an_ineligible_pending_player(): void
    {
        $tournament = $this->tournament();
        $team = $this->team($tournament);
        $player = $this->playerAged($tournament, 15);
        $team->players()->attach($player->id, ['status' => 'pending']);

        // The admin raises the minimum age after the request was made.
        $tournament->update(['min_age' => 16]);

        $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $player->id]))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('player_team', ['player_id' => $player->id, 'status' => 'pending']);
    }

    public function test_roster_with_ineligible_player_cannot_be_submitted_or_approved(): void
    {
        config(['brgyhoops.roster.min_players' => 1]);
        $tournament = $this->tournament();
        $team = $this->team($tournament);
        $player = $this->playerAged($tournament, 15);
        $team->players()->attach($player->id, ['status' => 'approved']);

        $this->assertSame([], RosterRules::submissionProblems($team));

        $tournament->update(['max_age' => 14]);
        $team->unsetRelation('tournament');

        $this->assertNotEmpty(RosterRules::submissionProblems($team));
        $this->assertNotEmpty(RosterRules::approvalProblems($team));
    }

    public function test_existing_player_without_birthdate_is_still_valid_for_open_tournaments(): void
    {
        $tournament = $this->tournament(['age_category' => null, 'min_age' => null, 'max_age' => null]);
        $team = $this->team($tournament);
        $player = $this->playerAged($tournament, null);

        $this->actingAs($player)->post(route('player.teams.request', $team))->assertSessionHas('success');
    }

    public function test_player_registration_requires_valid_birthdate(): void
    {
        $base = [
            'name' => 'Kid', 'email' => 'kid@example.com', 'password' => 'secret123',
            'password_confirmation' => 'secret123', 'role' => 'player',
        ];

        $this->post('/register', $base)->assertSessionHasErrors('birthdate');
        $this->post('/register', $base + ['birthdate' => now()->addDay()->toDateString()])->assertSessionHasErrors('birthdate');

        $this->post('/register', $base + ['birthdate' => '2010-05-01'])->assertRedirect('/login');
        $this->assertSame('2010-05-01', User::where('email', 'kid@example.com')->first()->birthdate->toDateString());

        // Managers do not need one.
        $this->post('/register', array_merge($base, ['email' => 'mgr@example.com', 'role' => 'team_manager']))
            ->assertRedirect('/login');
    }

    public function test_player_can_add_birthdate_on_profile(): void
    {
        $player = User::factory()->create(['role' => 'player']);

        $this->actingAs($player)->get(route('player.profile.edit'))->assertOk();
        $this->actingAs($player)
            ->put(route('player.profile.update'), ['birthdate' => '2009-01-02'])
            ->assertSessionHas('success');

        $this->assertSame('2009-01-02', $player->fresh()->birthdate->toDateString());

        $this->actingAs($player)->put(route('player.profile.update'), ['birthdate' => 'nope'])->assertSessionHasErrors('birthdate');
        $this->actingAs($this->manager)->get(route('player.profile.edit'))->assertForbidden();
    }

    public function test_rules_and_age_requirement_are_shown_escaped_without_birthdates(): void
    {
        $tournament = $this->tournament(['rules' => "<script>alert(1)</script>\nLine two"]);
        $team = $this->team($tournament, 'approved');
        $player = $this->playerAged($tournament, 15);
        $team->players()->attach($player->id, ['status' => 'approved']);

        $response = $this->get(route('public.tournament', $tournament))->assertOk()
            ->assertSee('Junior')
            ->assertSee('Ages 13–17')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;<br />', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee($player->birthdate->toDateString());

        $this->actingAs($this->manager)
            ->get(route('manager.open-tournaments.show', $tournament))
            ->assertOk()
            ->assertSee('Ages 13–17')
            ->assertSee('Line two');
    }

    public function test_birthdate_is_hidden_from_serialization(): void
    {
        $player = User::factory()->create(['role' => 'player', 'birthdate' => '2001-01-01']);

        $this->assertArrayNotHasKey('birthdate', $player->toArray());
    }

    /*
    | S4.2 — the existing 5–12 roster rule (config/brgyhoops.php, RosterRules).
    */

    public function test_default_roster_limits_are_five_to_twelve(): void
    {
        $this->assertSame(5, RosterRules::minPlayers());
        $this->assertSame(12, RosterRules::maxPlayers());
    }

    public function test_roster_limits_block_submission_below_five_and_joining_above_twelve(): void
    {
        $tournament = $this->tournament(['age_category' => null, 'min_age' => null, 'max_age' => null]);
        $team = $this->team($tournament);

        $players = User::factory()->count(12)->create(['role' => 'player']);
        $team->players()->attach($players->take(4)->pluck('id'), ['status' => 'approved']);

        $this->assertStringContainsString('at least 5', implode(' ', RosterRules::submissionProblems($team)));

        $team->players()->attach($players->slice(4)->pluck('id'), ['status' => 'approved']);
        $this->assertSame([], RosterRules::submissionProblems($team));

        $thirteenth = User::factory()->create(['role' => 'player']);
        $this->assertStringContainsString('full (12', RosterRules::joinBlocker($team, $thirteenth));
    }
}
