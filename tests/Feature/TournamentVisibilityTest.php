<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\User;
use App\Support\RosterRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * S4.10: each audience sees the published tournament information, and
 * private data stays private.
 */
class TournamentVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Tournament $tournament;
    private User $manager;
    private Team $approved;
    private Team $pending;
    private User $player;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->manager = User::factory()->create(['role' => 'team_manager', 'email' => 'secret.manager@example.com']);

        $this->tournament = Tournament::create([
            'name' => 'Visible Cup',
            'type' => 'inter_barangay',
            'tournament_format' => 'single_round_robin',
            'finals_format' => 'best_of_3',
            'age_category' => 'senior',
            'min_age' => 18,
            'max_age' => 40,
            'entry_fee' => 750,
            'rules' => 'Bring a valid ID.',
            'start_date' => Tournament::today()->subDay()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);

        $this->approved = $this->makeTeam('Approved Aces', 'approved');
        $this->pending = $this->makeTeam('Hidden Pending Five', 'pending');
        $rival = $this->makeTeam('Rival Rockets', 'approved');

        $this->player = User::factory()->create(['role' => 'player', 'birthdate' => '1999-04-05', 'email' => 'secret.player@example.com']);
        $this->approved->players()->attach($this->player->id, [
            'status' => RosterRules::ADMIN_REJECTED,
            'rejection_reason' => 'Internal reason text',
        ]);

        $payment = new TeamPayment();
        $payment->forceFill([
            'team_id' => $this->approved->id, 'tournament_id' => $this->tournament->id, 'amount' => 750,
            'proof_path' => 'payment-proofs/x/secret-file.png', 'proof_mime' => 'image/png', 'status' => 'rejected',
            'admin_note' => 'Private payment note',
        ])->save();

        Game::create([
            'tournament_id' => $this->tournament->id, 'home_team_id' => $this->approved->id, 'away_team_id' => $rival->id,
            'scheduled_at' => now()->subHour(), 'home_score' => 81, 'away_score' => 77, 'status' => 'completed',
        ]);
    }

    private function makeTeam(string $name, string $status): Team
    {
        $team = new Team();
        $team->forceFill([
            'tournament_id' => $this->tournament->id, 'user_id' => $this->manager->id,
            'name' => $name, 'application_status' => $status,
        ])->save();

        return $team;
    }

    public function test_public_page_shows_published_information(): void
    {
        $this->get(route('public.tournament', $this->tournament))
            ->assertOk()
            ->assertSee('Single Round Robin')
            ->assertSee('Best-of-3')
            ->assertSee('Senior')
            ->assertSee('Ages 18–40')
            ->assertSee('₱750.00')
            ->assertSee('Bring a valid ID.')
            ->assertSee('Approved Aces')
            ->assertSee('Completed Games')
            ->assertSee('81')
            ->assertSee('Team Standings');
    }

    public function test_public_page_hides_private_information(): void
    {
        $this->get(route('public.tournament', $this->tournament))
            ->assertOk()
            ->assertDontSee('Hidden Pending Five')
            ->assertDontSee('secret.manager@example.com')
            ->assertDontSee('secret.player@example.com')
            ->assertDontSee('1999-04-05')
            ->assertDontSee('Internal reason text')
            ->assertDontSee('Private payment note')
            ->assertDontSee('secret-file.png')
            ->assertDontSee('/payments/', false);
    }

    public function test_public_standings_list_only_approved_teams(): void
    {
        $response = $this->get(route('public.tournament', $this->tournament))->assertOk();
        $standings = $response->viewData('standings');

        $this->assertEqualsCanonicalizing(['Approved Aces', 'Rival Rockets'], array_map(fn ($row) => $row['team']->name, $standings));
    }

    public function test_manager_workspace_shows_published_details_and_own_statuses(): void
    {
        $this->tournament->users()->attach($this->manager->id);
        $this->actingAs($this->manager)->post(route('tournaments.select', $this->tournament));

        $this->actingAs($this->manager)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertSee('Ages 18–40')
            ->assertSee('Bring a valid ID.')
            ->assertSee('Internal reason text')      // their own player rejection
            ->assertSee('Private payment note')      // their own payment status
            ->assertDontSee('1999-04-05');
    }

    public function test_other_managers_do_not_see_private_team_details(): void
    {
        $other = User::factory()->create(['role' => 'team_manager']);
        $this->tournament->users()->attach($other->id);
        $this->actingAs($other)->post(route('tournaments.select', $this->tournament));

        $this->actingAs($other)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertDontSee('Internal reason text')
            ->assertDontSee('Private payment note')
            ->assertSee('Bring a valid ID.');

        $this->actingAs($other)->get(route('payments.proof', TeamPayment::sole()))->assertForbidden();
    }

    public function test_admin_review_screen_shows_review_information(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Internal reason text')
            ->assertSee('Rejected by admin');
    }
}
