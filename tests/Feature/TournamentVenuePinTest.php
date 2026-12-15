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
 * Tournament venue map pin: parsing, admin form, and directions to the court.
 */
class TournamentVenuePinTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_parses_coordinates_and_common_google_maps_links(): void
    {
        $cases = [
            '11.2041, 124.8504' => [11.2041, 124.8504],
            ' -11.2041 ,  -124.8504 ' => [-11.2041, -124.8504],
            'https://www.google.com/maps/@11.2041,124.8504,17z' => [11.2041, 124.8504],
            'https://www.google.com/maps/place/Bato+Court/@11.2000,124.8000,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d11.2041!4d124.8504' => [11.2041, 124.8504],
            'https://maps.google.com/?q=11.2041,124.8504' => [11.2041, 124.8504],
            'https://www.google.com/maps?q=11.2041%2C124.8504' => [11.2041, 124.8504],
            'https://www.google.com/maps/search/11.2041,+124.8504' => [11.2041, 124.8504],
            'https://www.google.com/maps/dir/?api=1&destination=11.2041,124.8504' => [11.2041, 124.8504],
        ];

        foreach ($cases as $input => $expected) {
            $this->assertSame($expected, GoogleMaps::parsePin($input), $input);
        }
    }

    public function test_it_rejects_unreadable_and_out_of_range_pins(): void
    {
        foreach (['', 'Bato basketball court', '91, 124.8', '11.2, 181', 'https://www.google.com/maps/place/Bato+Court', 'https://maps.app.goo.gl/AbCdEf123'] as $input) {
            $this->assertNull(GoogleMaps::parsePin($input), $input);
        }

        $this->assertTrue(GoogleMaps::isShortLink('https://maps.app.goo.gl/AbCdEf123'));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'name' => 'Pin Cup',
            'type' => 'inter_barangay',
            'venue' => 'BATO',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
            'tournament_format' => 'single_round_robin',
            'finals_format' => 'single_game',
        ], $extra);
    }

    public function test_admin_saves_clears_and_sees_errors_for_the_map_pin(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.tournaments.create'))
            ->assertOk()
            ->assertSee('name="map_pin"', false)
            ->assertSee('In Google Maps, long-press the court to drop a pin, then copy the coordinates.');

        $this->actingAs($admin)->post(route('admin.tournaments.store'), $this->payload([
            'map_pin' => 'https://www.google.com/maps/@11.2041,124.8504,17z',
        ]))->assertSessionHasNoErrors();

        $tournament = Tournament::sole();
        $this->assertEqualsWithDelta(11.2041, (float) $tournament->venue_lat, 0.0000001);
        $this->assertEqualsWithDelta(124.8504, (float) $tournament->venue_lng, 0.0000001);

        // The edit form shows it back as "lat, lng".
        $this->actingAs($admin)->get(route('admin.tournaments.edit', $tournament))
            ->assertSee('value="11.2041, 124.8504"', false);

        // Unreadable and short links get clear errors and change nothing.
        $this->actingAs($admin)->put(route('admin.tournaments.update', $tournament), $this->payload(['map_pin' => 'near the plaza']))
            ->assertSessionHasErrors(['map_pin' => GoogleMaps::PIN_ERROR]);
        $this->actingAs($admin)->put(route('admin.tournaments.update', $tournament), $this->payload(['map_pin' => 'https://maps.app.goo.gl/AbCdEf123']))
            ->assertSessionHasErrors(['map_pin' => GoogleMaps::SHORT_LINK_ERROR]);
        $this->assertNotNull($tournament->fresh()->venue_lat);

        // Blank clears it.
        $this->actingAs($admin)->put(route('admin.tournaments.update', $tournament), $this->payload(['map_pin' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull($tournament->fresh()->venue_lat);
    }

    public function test_directions_use_the_pin_when_set_and_fall_back_to_the_venue_name(): void
    {
        $tournament = Tournament::create($this->payload());
        $byName = GoogleMaps::directionsUrl(Barangays::mapQuery('BATO'));

        $this->assertSame($byName, $tournament->venueDirectionsUrl());

        $tournament->forceFill(['venue_lat' => 11.2041, 'venue_lng' => 124.8504])->save();
        $pinned = 'https://www.google.com/maps/dir/?api=1&destination=11.2041,124.8504';
        $this->assertSame($pinned, $tournament->fresh()->venueDirectionsUrl());

        // Manager open tournament page uses the pin.
        $manager = User::factory()->create(['role' => 'team_manager']);
        $this->actingAs($manager)->get(route('manager.open-tournaments.show', $tournament))
            ->assertSee('href="'.e($pinned).'"', false)
            ->assertDontSee('href="'.e($byName).'"', false);

        // A game with no venue of its own goes to the tournament pin; one with its own venue keeps it.
        $home = Team::create(['tournament_id' => $tournament->id, 'user_id' => $manager->id, 'name' => 'A']);
        $away = Team::create(['tournament_id' => $tournament->id, 'user_id' => $manager->id, 'name' => 'B']);
        $atTournament = Game::create(['tournament_id' => $tournament->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id, 'scheduled_at' => now()->addDay(), 'status' => 'scheduled']);
        $elsewhere = Game::create(['tournament_id' => $tournament->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id, 'scheduled_at' => now()->addDays(2), 'status' => 'scheduled', 'venue' => 'Town Gym']);

        $this->assertSame($pinned, $atTournament->directionsUrl());
        $this->assertStringContainsString('destination=Town%20Gym', $elsewhere->directionsUrl());
    }

    public function test_player_my_tournaments_directions_use_the_pin(): void
    {
        $tournament = Tournament::create($this->payload([
            'start_date' => Tournament::today()->subDay()->toDateString(),
            'end_date' => Tournament::today()->addWeek()->toDateString(),
        ]));
        $tournament->forceFill(['venue_lat' => 11.2041, 'venue_lng' => 124.8504])->save();

        $team = Team::create(['tournament_id' => $tournament->id, 'user_id' => User::factory()->create(['role' => 'team_manager'])->id, 'name' => 'Pinned Five']);
        $team->forceFill(['application_status' => 'approved'])->save();
        $player = User::factory()->create(['role' => 'player']);
        $team->players()->attach($player->id, ['status' => 'approved']);

        $this->actingAs($player)->get(route('player.teams.index'))
            ->assertOk()
            ->assertSee('href="https://www.google.com/maps/dir/?api=1&amp;destination=11.2041,124.8504"', false);
    }
}
