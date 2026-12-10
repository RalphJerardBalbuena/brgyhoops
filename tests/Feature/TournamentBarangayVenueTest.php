<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Barangays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * S4.11 primary venue barangay dropdown, and removal of the "Other" age
 * category option.
 */
class TournamentBarangayVenueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Barangay Cup',
            'type' => 'inter_barangay',
            ...$this->formatFields(),
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ], $overrides);
    }

    private function legacy(array $attributes = []): Tournament
    {
        return Tournament::create(array_merge([
            'name' => 'Legacy Cup',
            'type' => 'inter_barangay',
            'tournament_format' => 'single_round_robin',
            'finals_format' => 'single_game',
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ], $attributes));
    }

    /*
    | Primary venue
    */

    public function test_the_list_has_the_54_provided_barangays(): void
    {
        $this->assertCount(54, Barangays::ALL);
        $this->assertCount(54, array_unique(Barangays::ALL));
        $this->assertContains('PEÑALOSA', Barangays::ALL);
        $this->assertContains('STO. NIÑO', Barangays::ALL);
        $this->assertContains('P. BARRANTES', Barangays::ALL);
    }

    public function test_create_and_edit_forms_offer_every_barangay_in_an_optional_dropdown(): void
    {
        $tournament = $this->legacy(['venue' => 'BATO']);

        foreach ([route('admin.tournaments.create'), route('admin.tournaments.edit', $tournament)] as $url) {
            $response = $this->actingAs($this->admin)->get($url)->assertOk();
            $html = $response->getContent();

            $this->assertStringContainsString('<select id="venue" name="venue"', $html);
            $this->assertStringNotContainsString('<input id="venue"', $html);
            $this->assertStringNotContainsString('id="venue" name="venue" aria-describedby="venue-hint" required', $html);
            $response->assertSee('<option value="">Select a barangay</option>', false);

            foreach (Barangays::ALL as $barangay) {
                $response->assertSee('<option value="' . e($barangay) . '"', false);
            }

            $this->assertSame(55, substr_count(
                substr($html, strpos($html, '<select id="venue"'), strpos($html, '</select>', strpos($html, '<select id="venue"')) - strpos($html, '<select id="venue"')),
                '<option'
            ));
        }

        $this->actingAs($this->admin)->get(route('admin.tournaments.edit', $tournament))
            ->assertSee('<option value="BATO" selected', false);
    }

    public function test_selecting_a_barangay_saves_it_and_shows_it_with_the_municipality(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload(['venue' => 'SAN FRANCISCO EAST']))
            ->assertRedirect(route('admin.tournaments.index'))
            ->assertSessionHasNoErrors();

        $tournament = Tournament::sole();
        $this->assertSame('SAN FRANCISCO EAST', $tournament->venue);

        $this->actingAs($this->admin)->get(route('admin.tournaments.index'))->assertSee('SAN FRANCISCO EAST, Alangalang, Leyte');
        $this->get(route('public.tournament', $tournament))->assertOk()->assertSee('SAN FRANCISCO EAST');
        $this->assertSame('Barangay SAN FRANCISCO EAST, Alangalang, Leyte, Philippines', Barangays::mapQuery($tournament->venue));
    }

    public function test_primary_venue_may_stay_empty(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload(['venue' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull(Tournament::sole()->venue);
    }

    public function test_a_venue_outside_the_list_is_rejected_on_create(): void
    {
        foreach (['Some Gym, Quezon City', 'bato', 'Bato ', '<script>x</script>'] as $venue) {
            $this->actingAs($this->admin)
                ->post(route('admin.tournaments.store'), $this->payload(['venue' => $venue]))
                ->assertSessionHasErrors('venue');
        }

        $this->assertSame(0, Tournament::count());
    }

    public function test_legacy_venue_is_kept_on_edit_and_can_be_replaced_or_cleared(): void
    {
        $tournament = $this->legacy(['venue' => 'brgy bato covered court, alangalang leyte']);

        $this->actingAs($this->admin)->get(route('admin.tournaments.edit', $tournament))
            ->assertOk()
            ->assertSee('<option value="brgy bato covered court, alangalang leyte" selected>brgy bato covered court, alangalang leyte (current value, not in list)</option>', false);

        // Saved unchanged: kept exactly.
        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['venue' => 'brgy bato covered court, alangalang leyte', 'name' => 'Legacy Cup 2']))
            ->assertSessionHasNoErrors();
        $this->assertSame('brgy bato covered court, alangalang leyte', $tournament->fresh()->venue);
        $this->assertSame('Legacy Cup 2', $tournament->fresh()->name);

        // Omitted: kept.
        $this->actingAs($this->admin)->put(route('admin.tournaments.update', $tournament), $this->payload());
        $this->assertSame('brgy bato covered court, alangalang leyte', $tournament->fresh()->venue);

        // A different free-text value is refused.
        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['venue' => 'Another free text']))
            ->assertSessionHasErrors('venue');
        $this->assertSame('brgy bato covered court, alangalang leyte', $tournament->fresh()->venue);

        // Replaced by a barangay, then the legacy value is no longer accepted.
        $this->actingAs($this->admin)->put(route('admin.tournaments.update', $tournament), $this->payload(['venue' => 'BATO']))->assertSessionHasNoErrors();
        $this->assertSame('BATO', $tournament->fresh()->venue);
        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['venue' => 'brgy bato covered court, alangalang leyte']))
            ->assertSessionHasErrors('venue');

        // Cleared on purpose.
        $this->actingAs($this->admin)->put(route('admin.tournaments.update', $tournament), $this->payload(['venue' => '']))->assertSessionHasNoErrors();
        $this->assertNull($tournament->fresh()->venue);
    }

    public function test_legacy_venue_is_displayed_as_stored(): void
    {
        $tournament = $this->legacy(['venue' => 'brgy salvacion poblacion']);

        $this->get(route('public.tournament', $tournament))->assertOk()->assertSee('brgy salvacion poblacion');
        $this->assertSame('brgy salvacion poblacion', Barangays::display($tournament->venue));
        $this->assertSame('brgy salvacion poblacion', Barangays::mapQuery($tournament->venue));
    }

    public function test_game_venues_remain_free_text(): void
    {
        $tournament = $this->legacy(['venue' => 'BATO']);
        $teams = collect(['Home', 'Away'])->map(function ($name) use ($tournament) {
            $team = new Team();
            $team->forceFill(['tournament_id' => $tournament->id, 'user_id' => $this->admin->id, 'name' => $name, 'application_status' => 'approved'])->save();

            return $team;
        });

        $this->actingAs($this->admin)->post(route('tournaments.select', $tournament));
        $this->actingAs($this->admin)->post(route('games.store'), [
            'tournament_id' => $tournament->id,
            'home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
            'scheduled_at' => now()->addDays(10)->format('Y-m-d H:i'),
            'venue' => 'Municipal Gym, Tacloban City',
            'status' => 'scheduled',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Municipal Gym, Tacloban City', Game::sole()->venue);
        $this->actingAs($this->admin)->get(route('games.create'))->assertOk()->assertDontSee('Select a barangay');
    }

    /*
    | Age category
    */

    public function test_other_is_no_longer_offered_or_accepted_for_new_choices(): void
    {
        $this->assertSame(['midget', 'junior', 'senior'], array_keys(Tournament::AGE_CATEGORIES));

        foreach ([route('admin.tournaments.create'), route('admin.tournaments.edit', $this->legacy())] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()
                ->assertSee('<option value="midget"', false)
                ->assertSee('<option value="junior"', false)
                ->assertSee('<option value="senior"', false)
                ->assertDontSee('<option value="other"', false);
        }

        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload(['age_category' => 'other', 'min_age' => 10, 'max_age' => 20]))
            ->assertSessionHasErrors('age_category');

        $tournament = $this->legacy(['name' => 'Switch Cup', 'age_category' => 'junior', 'min_age' => 13, 'max_age' => 17]);
        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['age_category' => 'other', 'min_age' => 13, 'max_age' => 17]))
            ->assertSessionHasErrors('age_category');
        $this->assertSame('junior', $tournament->fresh()->age_category);

        $this->actingAs($this->admin)
            ->post(route('admin.tournaments.store'), $this->payload(['name' => 'Senior Cup', 'age_category' => 'senior', 'min_age' => 35, 'max_age' => 60]))
            ->assertSessionHasNoErrors();
    }

    public function test_a_legacy_other_category_is_preserved_on_edit(): void
    {
        $tournament = $this->legacy(['age_category' => 'other', 'min_age' => 10, 'max_age' => 50]);

        $this->assertSame('Other', $tournament->ageCategoryLabel());

        $this->actingAs($this->admin)->get(route('admin.tournaments.edit', $tournament))
            ->assertSee('<option value="other" selected>Other (current value, no longer offered)</option>', false);

        $this->actingAs($this->admin)
            ->put(route('admin.tournaments.update', $tournament), $this->payload(['age_category' => 'other', 'min_age' => 10, 'max_age' => 50, 'name' => 'Kept']))
            ->assertSessionHasNoErrors();

        $this->assertSame('other', $tournament->fresh()->age_category);
        $this->assertSame('Kept', $tournament->fresh()->name);
    }
}
