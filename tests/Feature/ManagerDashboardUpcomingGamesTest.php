<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The manager dashboard's Upcoming Games card shows the manager's next
 * 3 scheduled games, formatted like the Schedule page.
 */
class ManagerDashboardUpcomingGamesTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Tournament $tournament;

    private Team $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create(['role' => 'team_manager']);
        $this->tournament = Tournament::create(['name' => 'Dashboard Cup', 'status' => 'ongoing']);
        $this->tournament->users()->attach($this->manager->id);
        $this->mine = Team::create(['tournament_id' => $this->tournament->id, 'user_id' => $this->manager->id, 'name' => 'My Ballers']);
    }

    private function opponent(string $name): Team
    {
        $other = User::factory()->create(['role' => 'team_manager']);

        return Team::create(['tournament_id' => $this->tournament->id, 'user_id' => $other->id, 'name' => $name]);
    }

    private function game(Team $home, Team $away, string $when, array $extra = []): Game
    {
        return Game::create(array_merge([
            'tournament_id' => $this->tournament->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'scheduled_at' => $when,
            'status' => 'scheduled',
        ], $extra));
    }

    private function dashboard()
    {
        return $this->actingAs($this->manager)
            ->withSession(['active_tournament_id' => $this->tournament->id])
            ->get(route('manager.dashboard'))
            ->assertOk();
    }

    public function test_it_shows_the_next_three_scheduled_games_with_opponent_date_time_and_venue(): void
    {
        $this->travelTo('2026-12-01 08:00:00');

        $a = $this->opponent('Alpha Hoopers');
        $b = $this->opponent('Bravo Dunkers');
        $c = $this->opponent('Charlie Shooters');
        $d = $this->opponent('Delta Fourth');

        $this->game($this->mine, $a, '2026-12-05 18:30:00', ['venue' => 'Barangay Court 1']);
        $this->game($b, $this->mine, '2026-12-03 09:00:00');                       // away game, no venue
        $this->game($this->mine, $c, '2026-12-07 14:00:00', ['venue' => 'Gym 2']);
        $this->game($this->mine, $d, '2026-12-20 10:00:00', ['venue' => 'Later']);  // 4th: not shown

        // Never shown: past, completed, cancelled, and other managers' games.
        $this->game($this->mine, $a, '2026-11-20 10:00:00', ['venue' => 'Past Venue']);
        $this->game($this->mine, $b, '2026-12-04 10:00:00', ['status' => 'completed', 'venue' => 'Completed Venue']);
        $this->game($this->mine, $c, '2026-12-04 11:00:00', ['status' => 'cancelled', 'venue' => 'Cancelled Venue']);
        $this->game($a, $b, '2026-12-02 10:00:00', ['venue' => 'Not My Game']);

        $response = $this->dashboard();

        $response->assertSeeInOrder([
            'My Ballers vs Bravo Dunkers', 'Dec 03, 2026', '09:00 AM', 'TBA',
            'My Ballers vs Alpha Hoopers', 'Dec 05, 2026', '06:30 PM', 'Barangay Court 1',
            'My Ballers vs Charlie Shooters', 'Dec 07, 2026', '02:00 PM', 'Gym 2',
        ]);

        $this->assertSame(3, substr_count($response->getContent(), 'data-upcoming-game'));

        foreach (['Delta Fourth', 'Past Venue', 'Completed Venue', 'Cancelled Venue', 'Not My Game', 'No upcoming games scheduled', 'To be announced'] as $text) {
            $response->assertDontSee($text);
        }
    }

    public function test_it_says_no_upcoming_games_when_the_team_has_none(): void
    {
        // Only a finished game exists.
        $this->game($this->mine, $this->opponent('Old Rival'), now()->subDay(), ['status' => 'completed']);

        $this->dashboard()
            ->assertSee('No upcoming games scheduled')
            ->assertDontSee('To be announced')
            ->assertDontSee('data-upcoming-game', false);
    }

    public function test_a_manager_without_a_team_sees_no_upcoming_games(): void
    {
        $this->mine->delete();

        $this->dashboard()->assertSee('No upcoming games scheduled');
    }
}
