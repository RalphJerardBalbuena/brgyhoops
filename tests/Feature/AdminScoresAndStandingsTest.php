<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameScoreLog;
use App\Models\StandingAdjustment;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\GameScheduleChanged;
use App\Support\Standings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminScoresAndStandingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Tournament $tournament;

    private Team $home;

    private Team $away;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);

        $this->tournament = Tournament::create([
            'name' => 'Score Cup',
            'start_date' => Tournament::today()->subDays(2)->toDateString(),
            'end_date' => Tournament::today()->addDays(10)->toDateString(),
        ]);
        $this->tournament->users()->attach($this->manager->id);

        $this->home = $this->team('Home Hawks');
        $this->away = $this->team('Away Eagles');

        $this->game = Game::create([
            'tournament_id' => $this->tournament->id,
            'home_team_id' => $this->home->id,
            'away_team_id' => $this->away->id,
            'scheduled_at' => now()->addHour(),
            'status' => 'scheduled',
        ]);
    }

    private function team(string $name): Team
    {
        $team = new Team;
        $team->forceFill([
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->manager->id,
            'name' => $name,
            'application_status' => 'approved',
        ])->save();

        return $team;
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['active_tournament_id' => $this->tournament->id]);
    }

    private function row(Team $team): array
    {
        return collect(Standings::forTournament($this->tournament))->firstWhere('team.id', $team->id);
    }

    public function test_standings_come_from_game_results(): void
    {
        $this->assertSame(0, $this->row($this->home)['points']);
        $this->assertFalse($this->row($this->home)['adjusted']);
    }

    public function test_admin_enters_live_score_then_final_and_standings_recalculate(): void
    {
        $this->as($this->admin)->get(route('games.index'))
            ->assertOk()
            ->assertSee('action="'.route('games.score', $this->game).'"', false);

        // Live: the running score shows but does not count yet, and no schedule email.
        $this->as($this->admin)
            ->patch(route('games.score', $this->game), ['home_score' => 40, 'away_score' => 35, 'status' => 'live'])
            ->assertRedirect(route('games.index').'#game-'.$this->game->id)
            ->assertSessionHas('success');

        $this->assertSame('live', $this->game->fresh()->status);
        $this->assertSame(0, $this->row($this->home)['played']);
        Notification::assertNotSentTo($this->manager, GameScheduleChanged::class);

        $this->as($this->admin)->get(route('games.index'))->assertSee('data-live-game', false)->assertSee('badge-live', false);

        // Final: counts at once.
        $this->as($this->admin)
            ->patch(route('games.score', $this->game), ['home_score' => 70, 'away_score' => 75, 'status' => 'completed'])
            ->assertSessionHas('success');

        $this->assertSame(['played' => 1, 'wins' => 0, 'losses' => 1, 'points' => 1], array_intersect_key($this->row($this->home), array_flip(['played', 'wins', 'losses', 'points'])));
        $this->assertSame(2, $this->row($this->away)['points']);

        // Correcting a final score moves the win.
        $this->as($this->admin)
            ->patch(route('games.score', $this->game), ['home_score' => 80, 'away_score' => 75, 'status' => 'completed']);
        $this->assertSame(2, $this->row($this->home)['points']);
        $this->assertSame(0, $this->row($this->away)['wins']);

        // Every change is logged with who made it.
        $logs = GameScoreLog::where('game_id', $this->game->id)->orderBy('id')->get();
        $this->assertCount(3, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame(['scheduled', 'live'], [$logs[0]->old_status, $logs[0]->new_status]);
        $this->assertSame([70, 75, 80, 75], [(int) $logs[2]->old_home_score, (int) $logs[2]->old_away_score, (int) $logs[2]->new_home_score, (int) $logs[2]->new_away_score]);
    }

    public function test_final_score_needs_both_scores_and_a_winner(): void
    {
        $this->as($this->admin)
            ->patch(route('games.score', $this->game), ['home_score' => 50, 'status' => 'completed'])
            ->assertSessionHasErrors(['away_score'], null, 'score_'.$this->game->id);

        $this->as($this->admin)
            ->patch(route('games.score', $this->game), ['home_score' => 50, 'away_score' => 50, 'status' => 'completed'])
            ->assertSessionHasErrors(['home_score'], null, 'score_'.$this->game->id);

        $this->assertSame('scheduled', $this->game->fresh()->status);
        $this->assertSame(0, GameScoreLog::count());
    }

    public function test_full_edit_form_accepts_live_and_logs_score_changes(): void
    {
        $this->as($this->admin)->put(route('games.update', $this->game), [
            'home_team_id' => $this->home->id,
            'away_team_id' => $this->away->id,
            'scheduled_at' => $this->game->scheduled_at->format('Y-m-d H:i:s'),
            'home_score' => 10,
            'away_score' => 12,
            'status' => 'live',
        ])->assertSessionHasNoErrors();

        $this->assertSame('live', $this->game->fresh()->status);
        $this->assertSame(1, GameScoreLog::where('user_id', $this->admin->id)->count());
        Notification::assertNotSentTo($this->manager, GameScheduleChanged::class);
    }

    public function test_admin_adjusts_standings_with_a_reason_and_it_shows_as_adjusted(): void
    {
        $this->as($this->admin)->get(route('standings.index'))
            ->assertOk()
            ->assertSee('action="'.route('standings.teams.adjust', $this->home).'"', false);

        // A reason is required, and something must change.
        $this->as($this->admin)
            ->post(route('standings.teams.adjust', $this->home), ['points' => 2])
            ->assertSessionHasErrors(['reason'], null, 'adjust_'.$this->home->id);
        $this->as($this->admin)
            ->post(route('standings.teams.adjust', $this->home), ['reason' => 'Nothing to change'])
            ->assertSessionHasErrors(['wins'], null, 'adjust_'.$this->home->id);
        $this->assertSame(0, StandingAdjustment::count());

        $this->as($this->admin)
            ->post(route('standings.teams.adjust', $this->home), ['wins' => 1, 'points' => 2, 'reason' => 'Forfeit win: opponent no-show'])
            ->assertRedirect(route('standings.index').'#team-'.$this->home->id)
            ->assertSessionHas('success', 'Standing adjusted for Home Hawks: +1 W, +2 pts.');

        $this->as($this->admin)
            ->post(route('standings.teams.adjust', $this->away), ['points' => -1, 'reason' => 'Technical penalty']);

        $home = $this->row($this->home);
        $this->assertSame([1, 2, true], [$home['wins'], $home['points'], $home['adjusted']]);
        $this->assertSame(-1, $this->row($this->away)['points']);

        $adjustment = StandingAdjustment::where('team_id', $this->home->id)->first();
        $this->assertSame($this->admin->id, $adjustment->user_id);
        $this->assertSame('Forfeit win: opponent no-show', $adjustment->reason);

        // Shown as adjusted, with a log of who changed what and why.
        $this->as($this->admin)->get(route('standings.index'))
            ->assertSee('data-adjusted', false)
            ->assertSee('Adjusted')
            ->assertSee('data-adjustment-log', false)
            ->assertSeeInOrder(['Technical penalty', 'Ada Admin', 'Forfeit win: opponent no-show', 'Ada Admin']);

        // Managers see it as adjusted but cannot adjust.
        $this->as($this->manager)->get(route('standings.index'))
            ->assertOk()
            ->assertSee('Adjusted')
            ->assertDontSee('data-adjust-form', false);

        // The public dashboard shows the adjusted standings too.
        $this->get(route('public.tournament', $this->tournament))->assertOk()->assertSee('Adjusted');
    }

    public function test_only_admins_can_enter_scores_or_adjust(): void
    {
        foreach (['team_manager', 'player'] as $role) {
            $user = $role === 'team_manager' ? $this->manager : User::factory()->create(['role' => 'player']);

            $this->as($user)
                ->patch(route('games.score', $this->game), ['home_score' => 1, 'away_score' => 0, 'status' => 'completed'])
                ->assertForbidden();
            $this->as($user)
                ->post(route('standings.teams.adjust', $this->home), ['wins' => 5, 'reason' => 'Sneaky change'])
                ->assertForbidden();
        }

        $this->as($this->manager)->get(route('games.index'))->assertOk()->assertDontSee('data-score-form', false);

        $this->assertSame('scheduled', $this->game->fresh()->status);
        $this->assertSame(0, StandingAdjustment::count());
        $this->assertSame(0, GameScoreLog::count());
    }

    public function test_cannot_score_or_adjust_another_tournaments_team(): void
    {
        $other = Tournament::create(['name' => 'Other Cup']);
        $otherTeam = new Team;
        $otherTeam->forceFill(['tournament_id' => $other->id, 'user_id' => $this->manager->id, 'name' => 'Elsewhere', 'application_status' => 'approved'])->save();

        $this->as($this->admin)
            ->post(route('standings.teams.adjust', $otherTeam), ['wins' => 1, 'reason' => 'Wrong tournament'])
            ->assertForbidden();
    }
}
