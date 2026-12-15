<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Barangays;
use App\Support\GoogleMaps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GoogleMaps::directionsUrl() and the player's "My Tournaments" section.
 */
class DirectionsAndPlayerTournamentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_directions_url_prefers_coordinates_then_address_then_null(): void
    {
        $this->assertSame(
            'https://www.google.com/maps/dir/?api=1&destination=11.2041,124.8504',
            GoogleMaps::directionsUrl('Barangay Court', '11.2041', '124.8504')
        );
        $this->assertSame(
            'https://www.google.com/maps/dir/?api=1&destination=Barangay%20Bato%2C%20Alangalang%2C%20Leyte',
            GoogleMaps::directionsUrl('Barangay Bato, Alangalang, Leyte')
        );
        // Invalid coordinates fall back to the address.
        $this->assertStringContainsString('destination=Gym', GoogleMaps::directionsUrl('Gym', '999', '0'));
        $this->assertNull(GoogleMaps::directionsUrl(null));
        $this->assertNull(GoogleMaps::directionsUrl('TBA'));
    }

    public function test_venue_map_hides_the_directions_button_without_a_venue(): void
    {
        $html = view('components.venue-map', ['venue' => null])->render();

        $this->assertStringNotContainsString('Get Directions', $html);
    }

    public function test_manager_open_tournament_page_links_directions_with_the_correct_url(): void
    {
        $manager = User::factory()->create(['role' => 'team_manager']);
        $tournament = Tournament::create([
            'name' => 'Directions Cup',
            'venue' => 'Bato',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);
        $expected = GoogleMaps::directionsUrl(Barangays::mapQuery('Bato'));

        $this->actingAs($manager)->get(route('manager.open-tournaments.show', $tournament))
            ->assertOk()
            ->assertSee('href="'.e($expected).'"', false)
            ->assertSee('target="_blank" rel="noopener noreferrer"', false);
        $this->assertStringStartsWith('https://www.google.com/maps/dir/?api=1&destination=', $expected);
    }

    private function playerOn(Team $team, User $player, string $status = 'approved'): void
    {
        $team->players()->attach($player->id, ['status' => $status]);
    }

    private function teamIn(Tournament $tournament, string $name, string $applicationStatus = 'approved'): Team
    {
        $team = Team::create([
            'tournament_id' => $tournament->id,
            'user_id' => User::factory()->create(['role' => 'team_manager'])->id,
            'name' => $name,
        ]);
        $team->forceFill(['application_status' => $applicationStatus])->save();

        return $team;
    }

    private function tournament(string $name, int $startOffsetDays, int $endOffsetDays, ?string $venue = 'Bato'): Tournament
    {
        return Tournament::create([
            'name' => $name,
            'venue' => $venue,
            'start_date' => Tournament::today()->addDays($startOffsetDays)->toDateString(),
            'end_date' => Tournament::today()->addDays($endOffsetDays)->toDateString(),
        ]);
    }

    public function test_player_sees_ongoing_and_upcoming_tournaments_with_next_game_and_directions(): void
    {
        $player = User::factory()->create(['role' => 'player']);

        $ongoing = $this->tournament('Ongoing League', -3, 10);
        $upcoming = $this->tournament('Upcoming Cup', 20, 40, null);
        $finished = $this->tournament('Finished Classic', -40, -20);
        $unapproved = $this->tournament('Pending Open', 15, 30);

        $mine = $this->teamIn($ongoing, 'Bato Ballers');
        $this->playerOn($mine, $player);
        $this->playerOn($this->teamIn($upcoming, 'Future Five'), $player);
        $this->playerOn($this->teamIn($finished, 'Old Guard'), $player);
        $this->playerOn($this->teamIn($unapproved, 'Waiting Team', 'pending'), $player);

        $rival = $this->teamIn($ongoing, 'Rival Hoopers');
        Game::create([
            'tournament_id' => $ongoing->id,
            'home_team_id' => $rival->id,
            'away_team_id' => $mine->id,
            'scheduled_at' => now()->addDays(2)->setTime(17, 30),
            'status' => 'scheduled',
        ]);

        // Home opens on the tournament being played now, with the next game first.
        $response = $this->actingAs($player)->get(route('player.teams.index'))->assertOk();

        $response->assertSee('data-next-game-card', false)
            ->assertSeeInOrder(['Next game', 'vs Rival Hoopers', now()->addDays(2)->format('D, M d'), '05:30 PM', 'Get Directions', 'Ongoing League', 'Playing now', 'Bato Ballers'])
            ->assertSee('href="'.e(GoogleMaps::directionsUrl(Barangays::mapQuery('Bato'))).'"', false);

        // Finished and not-yet-approved tournaments never show on Home.
        preg_match('#<section[^>]*data-my-team.*?</section>#s', $response->getContent(), $section);
        $this->assertStringNotContainsString('Finished Classic', $section[0]);
        $this->assertStringNotContainsString('Pending Open', $section[0]);

        // Switching to the upcoming tournament: no games yet, so its dates instead.
        $this->actingAs($player)->post(route('player.tournaments.select'), ['tournament_id' => $upcoming->id]);
        $this->actingAs($player)->get(route('player.teams.index'))
            ->assertSeeInOrder(['No games scheduled yet', 'Upcoming Cup runs', 'Coming up', 'Future Five'])
            ->assertDontSee('data-next-game-directions', false);
    }

    public function test_player_without_a_tournament_sees_the_friendly_message(): void
    {
        $player = User::factory()->create(['role' => 'player']);

        $this->actingAs($player)->get(route('player.teams.index'))
            ->assertOk()
            ->assertSee('data-player-empty', false)
            ->assertSee('No tournaments are open right now.');
    }
}
