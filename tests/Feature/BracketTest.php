<?php

namespace Tests\Feature;

use App\Models\Bracket;
use App\Models\BracketMatch;
use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Brackets;
use App\Support\Standings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * S4.9 randomized, saved brackets with byes and progression.
 */
class BracketTest extends TestCase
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

    private function tournament(string $format, string $finals = 'single_game', array $extra = []): Tournament
    {
        return Tournament::create(array_merge([
            'name' => 'Bracket Cup',
            'type' => 'inter_barangay',
            'tournament_format' => $format,
            'finals_format' => $finals,
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ], $extra));
    }

    /** @return Collection<int, Team> */
    private function teams(Tournament $tournament, int $count, string $status = 'approved'): Collection
    {
        return collect(range(1, $count))->map(function ($i) use ($tournament, $status) {
            $team = new Team();
            $team->forceFill([
                'tournament_id' => $tournament->id,
                'user_id' => $this->manager->id,
                'name' => "Team {$status} {$i}",
                'application_status' => $status,
            ])->save();

            return $team;
        });
    }

    private function generate(Tournament $tournament, array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $tournament), $data);
    }

    private function bracketMatches(Tournament $tournament): Collection
    {
        return BracketMatch::whereHas('bracket', fn ($q) => $q->where('tournament_id', $tournament->id))
            ->orderBy('id')->get();
    }

    private function play(Tournament $tournament, BracketMatch $match, int $home, int $away): Game
    {
        return Game::create([
            'tournament_id' => $tournament->id,
            'home_team_id' => $match->home_team_id,
            'away_team_id' => $match->away_team_id,
            'scheduled_at' => now()->addDay(),
            'home_score' => $home,
            'away_score' => $away,
            'status' => 'completed',
        ]);
    }

    private function signature(Tournament $tournament): array
    {
        return $this->bracketMatches($tournament)->map->only(['stage', 'round', 'position', 'home_team_id', 'away_team_id', 'is_bye'])->all();
    }

    /*
    | Round robin
    */

    public function test_round_robin_every_team_plays_every_other_once(): void
    {
        $tournament = $this->tournament('single_round_robin');
        $teams = $this->teams($tournament, 4);

        $this->generate($tournament)->assertSessionHas('success')->assertSessionHas('bracket_reveal', true);

        $matches = $this->bracketMatches($tournament);
        $this->assertCount(6, $matches);
        $this->assertSame(0, $matches->where('is_bye', true)->count());
        $this->assertSame([1, 2, 3], $matches->pluck('round')->unique()->sort()->values()->all());

        $pairs = $matches->map(fn ($m) => collect([$m->home_team_id, $m->away_team_id])->sort()->join('-'))->unique();
        $this->assertCount(6, $pairs);
        $this->assertEqualsCanonicalizing(range(1, 6), $matches->pluck('game_number')->all());

        // No team plays twice in one round.
        foreach ($matches->groupBy('round') as $round) {
            $ids = $round->flatMap(fn ($m) => [$m->home_team_id, $m->away_team_id]);
            $this->assertSame($ids->count(), $ids->unique()->count());
        }
    }

    public function test_round_robin_with_odd_teams_gives_byes_that_are_not_games(): void
    {
        $tournament = $this->tournament('single_round_robin');
        $this->teams($tournament, 5);

        $this->generate($tournament);

        $matches = $this->bracketMatches($tournament);
        $this->assertCount(10, $matches->where('is_bye', false));
        $this->assertCount(5, $matches->where('is_bye', true));
        $this->assertTrue($matches->where('is_bye', true)->every(fn ($m) => $m->game_number === null && $m->away_team_id === null));
        // Each team sits out exactly once.
        $this->assertCount(5, $matches->where('is_bye', true)->pluck('home_team_id')->unique());
        $this->assertSame(0, Game::count());
    }

    /*
    | Single elimination
    */

    public function test_single_elimination_with_byes_advances_bye_teams(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 5);

        $this->generate($tournament);

        $matches = $this->bracketMatches($tournament);
        $this->assertCount(7, $matches); // 8-slot bracket: 4 + 2 + 1
        $roundOne = $matches->where('round', 1);
        $this->assertCount(3, $roundOne->where('is_bye', true));
        $this->assertCount(1, $roundOne->where('is_bye', false));

        // Byes advance automatically, never as games.
        foreach ($roundOne->where('is_bye', true) as $bye) {
            $this->assertSame($bye->home_team_id, $bye->winner_team_id);
            $next = BracketMatch::find($bye->next_match_id);
            $this->assertContains($bye->home_team_id, [$next->home_team_id, $next->away_team_id]);
        }

        $this->assertSame(0, Game::count());
        $this->assertTrue(collect(Standings::forTournament($tournament))->every(fn ($row) => $row['played'] === 0));

        // Every team appears exactly once in round one; two byes never meet.
        $ids = $roundOne->flatMap(fn ($m) => [$m->home_team_id, $m->away_team_id])->filter();
        $this->assertCount(5, $ids->unique());
    }

    public function test_labels_and_game_numbers_for_eight_teams(): void
    {
        $tournament = $this->tournament('single_elimination', 'best_of_3');
        $this->teams($tournament, 8);

        $this->generate($tournament);

        $matches = $this->bracketMatches($tournament);
        $this->assertSame(['Quarterfinals', 'Semifinals', 'Finals (Best-of-3)'], $matches->pluck('label')->unique()->values()->all());
        $this->assertSame(range(1, 7), $matches->pluck('game_number')->all());

        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $tournament))
            ->assertOk()
            ->assertSee('Game 1')
            ->assertSee('Semifinals')
            ->assertSee('Finals (Best-of-3)');
    }

    public function test_two_teams_go_straight_to_the_final(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 2);

        $this->generate($tournament);

        $this->assertSame(['Finals'], $this->bracketMatches($tournament)->pluck('label')->all());
    }

    public function test_winners_advance_from_game_results(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 4);
        $this->generate($tournament);

        $semis = $this->bracketMatches($tournament)->where('round', 1)->values();

        // A scheduled game links but decides nothing.
        $game = Game::create([
            'tournament_id' => $tournament->id, 'home_team_id' => $semis[0]->home_team_id, 'away_team_id' => $semis[0]->away_team_id,
            'scheduled_at' => now()->addDay(), 'status' => 'scheduled',
        ]);
        $this->assertSame($semis[0]->id, $game->fresh()->bracket_match_id);
        $this->assertNull($semis[0]->fresh()->winner_team_id);

        $game->update(['home_score' => 70, 'away_score' => 65, 'status' => 'completed']);

        $winner = $semis[0]->home_team_id;
        $this->assertSame($winner, $semis[0]->fresh()->winner_team_id);
        $final = BracketMatch::find($semis[0]->next_match_id);
        $this->assertContains($winner, [$final->home_team_id, $final->away_team_id]);

        // Correcting the score updates the progression.
        $game->update(['home_score' => 60]);
        $this->assertSame($semis[0]->away_team_id, $semis[0]->fresh()->winner_team_id);

        // Deleting the game undoes it.
        $game->delete();
        $this->assertNull($semis[0]->fresh()->winner_team_id);
        $slot = $semis[0]->next_slot . '_team_id';
        $this->assertNull(BracketMatch::find($semis[0]->next_match_id)->{$slot});
    }

    public function test_best_of_three_final_needs_two_wins(): void
    {
        $tournament = $this->tournament('single_elimination', 'best_of_3');
        $this->teams($tournament, 2);
        $this->generate($tournament);
        $final = $this->bracketMatches($tournament)->first();

        $this->play($tournament, $final, 80, 70);
        $this->assertNull($final->fresh()->winner_team_id);

        $this->play($tournament, $final, 60, 70);
        $this->assertNull($final->fresh()->winner_team_id);

        $this->play($tournament, $final, 90, 70);
        $this->assertSame($final->home_team_id, $final->fresh()->winner_team_id);
        $this->assertSame(3, $final->games()->count());
    }

    /*
    | Combination
    */

    public function test_combination_groups_then_knockout_of_qualifiers(): void
    {
        $tournament = $this->tournament('combination', 'single_game', ['group_count' => 2, 'qualifiers_per_group' => 2]);
        $this->teams($tournament, 8);

        $this->generate($tournament)->assertSessionHas('success');

        $matches = $this->bracketMatches($tournament);
        $group = $matches->where('stage', 'group');
        $this->assertCount(12, $group); // two groups of four: 6 games each
        foreach ([1, 2] as $number) {
            $members = $group->where('group_number', $number)->flatMap(fn ($m) => [$m->home_team_id, $m->away_team_id])->unique();
            $this->assertCount(4, $members);
        }

        $knockout = $matches->where('stage', 'knockout');
        $this->assertSame(['Semifinals', 'Finals'], $knockout->pluck('label')->unique()->values()->all());
        $this->assertSame(['Group A #1', 'Group B #2'], [$knockout->first()->home_placeholder, $knockout->first()->away_placeholder]);
        $this->assertNull($knockout->first()->home_team_id);

        // Play every group game: the home team always wins.
        foreach ($group as $match) {
            $this->play($tournament, $match, 80, 60);
        }

        $semi = BracketMatch::find($knockout->first()->id);
        $this->assertNotNull($semi->home_team_id);
        $this->assertNotNull($semi->away_team_id);

        // Group A winner: most wins, then point difference, then lowest id.
        $groupA = $group->where('group_number', 1);
        $table = $groupA->flatMap(fn ($m) => [$m->home_team_id, $m->away_team_id])->unique()
            ->mapWithKeys(fn ($id) => [$id => [
                -$groupA->where('home_team_id', $id)->count(),
                -(20 * $groupA->where('home_team_id', $id)->count() - 20 * $groupA->where('away_team_id', $id)->count()),
                $id,
            ]]);
        $expected = $table->sort()->keys()->first();
        $this->assertSame($expected, $semi->home_team_id);
    }

    public function test_combination_settings_are_validated(): void
    {
        $tournament = $this->tournament('combination', 'single_game', ['group_count' => 4, 'qualifiers_per_group' => 1]);
        $this->teams($tournament, 6);

        $this->generate($tournament)->assertSessionHas('error');
        $this->assertSame(0, Bracket::count());

        $tournament->update(['group_count' => 2, 'qualifiers_per_group' => 3]);
        $this->generate($tournament)->assertSessionHas('error');
        $this->assertSame(0, Bracket::count());

        // The tournament form requires them for the combination format.
        $this->actingAs($this->admin)->put(route('admin.tournaments.update', $tournament), [
            'name' => 'Bracket Cup', 'type' => 'inter_barangay', 'tournament_format' => 'combination', 'finals_format' => 'single_game',
            'start_date' => $tournament->start_date->toDateString(), 'end_date' => $tournament->end_date->toDateString(),
            'group_count' => '', 'qualifiers_per_group' => '',
        ])->assertSessionHasErrors(['group_count', 'qualifiers_per_group']);
    }

    /*
    | Eligibility, persistence, regeneration
    */

    public function test_only_approved_non_eliminated_teams_are_drawn(): void
    {
        $tournament = $this->tournament('single_round_robin');
        $approved = $this->teams($tournament, 3);
        $this->teams($tournament, 2, 'pending');
        $approved->first()->forceFill(['eliminated_at' => now()])->save();

        $this->generate($tournament);

        $ids = $this->bracketMatches($tournament)->flatMap(fn ($m) => [$m->home_team_id, $m->away_team_id])->filter()->unique()->sort()->values();
        $this->assertEquals($approved->slice(1)->pluck('id')->sort()->values(), $ids);
    }

    public function test_needs_two_teams_and_a_format(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 1);
        $this->generate($tournament)->assertSessionHas('error');

        $legacy = $this->tournament('single_elimination', 'single_game', ['name' => 'Legacy', 'tournament_format' => null]);
        $this->teams($legacy, 4);
        $this->generate($legacy)->assertSessionHas('error');

        $this->assertSame(0, Bracket::count());
    }

    public function test_refreshing_never_reshuffles_and_duplicates_are_refused(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 6);
        $this->generate($tournament);
        $before = $this->signature($tournament);

        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $tournament))->assertOk();
        $this->get(route('public.bracket', $tournament))->assertOk();
        $this->assertSame($before, $this->signature($tournament));

        $this->generate($tournament)->assertSessionHas('error');
        $this->assertSame(1, Bracket::count());
        $this->assertSame($before, $this->signature($tournament));

        $this->assertSame([Brackets::ALREADY_GENERATED . ' Confirm regeneration to replace it.'], Brackets::generate($tournament, $this->admin));
    }

    public function test_confirmed_regeneration_replaces_the_bracket_before_games_start(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 4);
        $this->generate($tournament);
        $oldIds = $this->bracketMatches($tournament)->pluck('id');

        $this->generate($tournament, ['confirm_regenerate' => 1])->assertSessionHas('success');

        $this->assertSame(1, Bracket::count());
        $this->assertEmpty($this->bracketMatches($tournament)->pluck('id')->intersect($oldIds));
    }

    public function test_regeneration_after_games_started_needs_the_protected_override(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 4);
        $this->generate($tournament);
        $game = $this->play($tournament, $this->bracketMatches($tournament)->first(), 70, 60);
        $before = $this->signature($tournament);

        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $tournament))
            ->assertSee('Ordinary regeneration is disabled');

        $this->generate($tournament, ['confirm_regenerate' => 1])->assertSessionHas('error');
        $this->generate($tournament, ['confirm_regenerate' => 1, 'override_started' => 1, 'confirm_name' => 'wrong'])->assertSessionHas('error');
        $this->assertSame($before, $this->signature($tournament));

        $this->generate($tournament, ['confirm_regenerate' => 1, 'override_started' => 1, 'confirm_name' => 'Bracket Cup'])
            ->assertSessionHas('success');

        // The played game and its result are kept, only unlinked.
        $this->assertNotNull($game->fresh());
        $this->assertSame(70, (int) $game->fresh()->home_score);
    }

    public function test_bracket_management_is_admin_only_and_public_view_is_read_only(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 4);

        $this->actingAs($this->manager)->post(route('admin.tournaments.bracket.generate', $tournament))->assertForbidden();
        $this->actingAs($this->manager)->get(route('admin.tournaments.bracket', $tournament))->assertForbidden();
        $this->assertSame(0, Bracket::count());

        auth()->logout();
        $this->get(route('public.bracket', $tournament))->assertOk()->assertSee('has not been drawn yet');
        $this->assertSame(0, Bracket::count());

        $this->generate($tournament);
        auth()->logout();
        $this->get(route('public.bracket', $tournament))
            ->assertOk()
            ->assertSee('Team approved 1')
            ->assertSee('data-bracket-board', false)
            ->assertDontSee('confirm_regenerate')
            ->assertDontSee($this->manager->email);
    }

    public function test_reveal_animation_plays_only_right_after_generation(): void
    {
        $tournament = $this->tournament('single_elimination');
        $this->teams($tournament, 4);

        $this->generate($tournament)->assertRedirect(route('admin.tournaments.bracket', $tournament));
        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $tournament))->assertSee('data-reveal="1"', false);
        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $tournament))->assertSee('data-reveal="0"', false);
    }
}
