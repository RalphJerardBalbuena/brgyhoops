<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Bracket;
use App\Models\BracketMatch;
use App\Models\Game;
use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Finalization audit fixes: safe team deletion, forgot-password page,
 * announcements, bracket guidance and login throttling.
 */
class FinalizationFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private Tournament $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);

        $this->tournament = Tournament::create([
            'name' => 'Final Cup',
            'type' => 'inter_barangay',
            'tournament_format' => 'single_elimination',
            'finals_format' => 'single_game',
            'start_date' => Tournament::today()->subDay()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);
        $this->tournament->users()->attach($this->manager->id);
    }

    private function team(string $name, string $status = 'draft', ?User $owner = null): Team
    {
        $team = new Team();
        $team->forceFill([
            'tournament_id' => $this->tournament->id,
            'user_id' => ($owner ?? $this->manager)->id,
            'name' => $name,
            'application_status' => $status,
        ])->save();

        return $team;
    }

    private function deleteTeam(Team $team)
    {
        return $this->actingAs($this->manager)
            ->withSession(['active_tournament_id' => $this->tournament->id])
            ->delete(route('teams.destroy', $team));
    }

    /*
    | 1. Team deletion never removes games or history
    */

    public function test_a_draft_team_without_history_can_be_deleted(): void
    {
        $team = $this->team('Draft Five');
        $team->players()->attach(User::factory()->create(['role' => 'player'])->id, ['status' => 'pending']);

        $this->deleteTeam($team)->assertSessionHas('success', 'Team deleted successfully.');

        $this->assertNull($team->fresh());
    }

    public function test_a_rejected_team_without_history_can_be_deleted(): void
    {
        $team = $this->team('Rejected Five', 'rejected');

        $this->deleteTeam($team)->assertSessionHas('success');
        $this->assertNull($team->fresh());
    }

    public function test_an_approved_team_with_played_games_cannot_be_deleted(): void
    {
        $team = $this->team('Champions', 'approved');
        $rival = $this->team('Rivals', 'approved', User::factory()->create(['role' => 'team_manager']));
        $game = Game::create([
            'tournament_id' => $this->tournament->id, 'home_team_id' => $team->id, 'away_team_id' => $rival->id,
            'scheduled_at' => now()->subDay(), 'home_score' => 80, 'away_score' => 72, 'status' => 'completed',
        ]);

        $this->deleteTeam($team)
            ->assertRedirect(route('teams.index'))
            ->assertSessionHas('error', 'An approved team cannot be deleted; it is part of the tournament record.');

        $this->assertNotNull($team->fresh());
        $this->assertNotNull($game->fresh());
        $this->assertSame(80, (int) $game->fresh()->home_score);
    }

    public function test_pending_teams_cannot_be_deleted(): void
    {
        $team = $this->team('Under Review', 'pending');

        $this->deleteTeam($team)->assertSessionHas('error', 'This team is awaiting admin review and cannot be deleted.');
        $this->assertNotNull($team->fresh());
    }

    public function test_a_draft_or_rejected_team_with_games_cannot_be_deleted(): void
    {
        $team = $this->team('Was Approved', 'rejected');
        $rival = $this->team('Other', 'approved', User::factory()->create(['role' => 'team_manager']));
        $game = Game::create([
            'tournament_id' => $this->tournament->id, 'home_team_id' => $rival->id, 'away_team_id' => $team->id,
            'scheduled_at' => now()->addDay(), 'status' => 'scheduled',
        ]);

        $this->deleteTeam($team)->assertSessionHas('error', 'This team has games on the schedule or in the results, so it cannot be deleted.');

        $this->assertNotNull($team->fresh());
        $this->assertNotNull($game->fresh());
    }

    public function test_a_team_with_a_payment_record_cannot_be_deleted(): void
    {
        $team = $this->team('Paid Draft');
        $payment = new TeamPayment();
        $payment->forceFill([
            'team_id' => $team->id, 'tournament_id' => $this->tournament->id, 'amount' => 500,
            'proof_path' => 'payment-proofs/x/p.png', 'proof_mime' => 'image/png', 'status' => 'rejected',
        ])->save();

        $this->deleteTeam($team)->assertSessionHas('error', 'This team has a payment record, so it cannot be deleted.');
        $this->assertNotNull($team->fresh());
        $this->assertSame(1, TeamPayment::count());
    }

    public function test_a_team_in_a_bracket_cannot_be_deleted(): void
    {
        $team = $this->team('Bracketed', 'rejected');
        $bracket = new Bracket();
        $bracket->forceFill(['tournament_id' => $this->tournament->id, 'format' => 'single_elimination', 'generated_at' => now()])->save();
        $fixture = new BracketMatch();
        $fixture->forceFill([
            'bracket_id' => $bracket->id, 'stage' => 'knockout', 'round' => 1, 'position' => 1,
            'label' => 'Finals', 'home_team_id' => $team->id, 'is_bye' => true, 'winner_team_id' => $team->id,
        ])->save();

        $this->deleteTeam($team)->assertSessionHas('error', 'This team is part of a tournament bracket, so it cannot be deleted.');

        $this->assertNotNull($team->fresh());
        $this->assertSame($team->id, (int) $fixture->fresh()->home_team_id);
    }

    public function test_teams_page_offers_delete_only_for_deletable_teams(): void
    {
        $draft = $this->team('Can Go');
        $approved = $this->team('Must Stay', 'approved');

        $this->actingAs($this->manager)
            ->withSession(['active_tournament_id' => $this->tournament->id])
            ->get(route('teams.index'))
            ->assertOk()
            ->assertSee('action="' . route('teams.destroy', $draft) . '"', false)
            ->assertDontSee('action="' . route('teams.destroy', $approved) . '"', false)
            ->assertSee('This team is part of the tournament record and cannot be deleted.');
    }

    /*
    | 2. Forgot password
    */

    public function test_forgot_password_page_has_a_working_reset_link_form(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Enter the email address linked to your account')
            ->assertSee(route('password.email'), false)
            ->assertSee('name="email"', false)
            ->assertSee('Send Password Reset Link')
            ->assertDontSee('action="#"', false)
            ->assertDontSee('Please contact your administrator to reset your password.');
    }

    /*
    | 3. Announcements
    */

    private function announcement(array $attributes = []): Announcement
    {
        $announcement = new Announcement();
        $announcement->forceFill(array_merge([
            'title' => 'Opening day',
            'body' => 'Games start at 8 AM.',
            'status' => 'published',
            'published_at' => now(),
        ], $attributes))->save();

        return $announcement;
    }

    public function test_admin_creates_draft_and_published_announcements(): void
    {
        $this->actingAs($this->admin)->get(route('admin.announcements.create'))->assertOk()->assertSee('name="title"', false);

        $this->actingAs($this->admin)->post(route('admin.announcements.store'), [
            'title' => 'Draft note', 'body' => 'Not yet.', 'status' => 'draft',
        ])->assertRedirect(route('admin.announcements.index'))->assertSessionHas('success', 'Announcement saved as a draft.');

        $this->actingAs($this->admin)->post(route('admin.announcements.store'), [
            'title' => 'Schedule out', 'body' => "Line one\nLine two", 'status' => 'published', 'tournament_id' => $this->tournament->id,
        ])->assertSessionHas('success', 'Announcement published.');

        $draft = Announcement::where('title', 'Draft note')->sole();
        $published = Announcement::where('title', 'Schedule out')->sole();

        $this->assertNull($draft->published_at);
        $this->assertNotNull($published->published_at);
        $this->assertSame($this->tournament->id, $published->tournament_id);
        $this->assertSame($this->admin->id, $published->created_by);

        $this->actingAs($this->admin)->get(route('admin.announcements.index'))
            ->assertOk()->assertSee('Draft note')->assertSee('Schedule out')->assertSee('Draft')->assertSee('Published');
    }

    public function test_announcement_validation(): void
    {
        $this->actingAs($this->admin)->post(route('admin.announcements.store'), [
            'title' => '', 'body' => '', 'status' => 'live', 'tournament_id' => 999999,
        ])->assertSessionHasErrors(['title', 'body', 'status', 'tournament_id']);

        $this->actingAs($this->admin)->post(route('admin.announcements.store'), [
            'title' => str_repeat('t', 151), 'body' => 'x', 'status' => 'draft',
        ])->assertSessionHasErrors('title');

        $this->assertSame(0, Announcement::count());
    }

    public function test_admin_edits_publishes_unpublishes_and_deletes(): void
    {
        $announcement = $this->announcement(['status' => 'draft', 'published_at' => null]);

        $this->actingAs($this->admin)->get(route('admin.announcements.edit', $announcement))->assertOk()->assertSee('Opening day');

        $this->actingAs($this->admin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Opening day (updated)', 'body' => 'Games start at 9 AM.', 'status' => 'published',
        ])->assertSessionHas('success', 'Announcement updated.');

        $announcement->refresh();
        $this->assertSame('Opening day (updated)', $announcement->title);
        $this->assertTrue($announcement->isPublished());
        $firstPublished = $announcement->published_at;
        $this->assertNotNull($firstPublished);

        // Editing a published one keeps its publication time.
        $this->travel(1)->hours();
        $this->actingAs($this->admin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Opening day (updated)', 'body' => 'Typo fixed.', 'status' => 'published',
        ]);
        $this->assertEquals($firstPublished, $announcement->fresh()->published_at);

        // Back to draft: hidden again.
        $this->actingAs($this->admin)->put(route('admin.announcements.update', $announcement), [
            'title' => 'Opening day (updated)', 'body' => 'Typo fixed.', 'status' => 'draft',
        ]);
        $this->assertNull($announcement->fresh()->published_at);

        $this->actingAs($this->admin)->delete(route('admin.announcements.destroy', $announcement))
            ->assertSessionHas('success', 'Announcement deleted.');
        $this->assertNull($announcement->fresh());
    }

    public function test_announcement_management_is_admin_only(): void
    {
        $announcement = $this->announcement();
        $player = User::factory()->create(['role' => 'player']);

        foreach ([$this->manager, $player] as $user) {
            $this->actingAs($user)->get(route('admin.announcements.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.announcements.create'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.announcements.store'), ['title' => 'x', 'body' => 'y', 'status' => 'published'])->assertForbidden();
            $this->actingAs($user)->get(route('admin.announcements.edit', $announcement))->assertForbidden();
            $this->actingAs($user)->put(route('admin.announcements.update', $announcement), ['title' => 'Hacked', 'body' => 'y', 'status' => 'published'])->assertForbidden();
            $this->actingAs($user)->delete(route('admin.announcements.destroy', $announcement))->assertForbidden();
        }

        $this->assertSame('Opening day', $announcement->fresh()->title);
        $this->assertSame(1, Announcement::count());
    }

    public function test_guests_cannot_manage_announcements(): void
    {
        $announcement = $this->announcement();

        $this->get(route('admin.announcements.index'))->assertRedirect('/login');
        $this->post(route('admin.announcements.store'), ['title' => 'x', 'body' => 'y', 'status' => 'published'])->assertRedirect('/login');
        $this->delete(route('admin.announcements.destroy', $announcement))->assertRedirect('/login');

        $this->assertSame(1, Announcement::count());
    }

    public function test_public_sees_only_published_announcements(): void
    {
        $this->announcement(['title' => 'Public News']);
        $this->announcement(['title' => 'Secret Draft', 'status' => 'draft', 'published_at' => null]);
        $this->announcement(['title' => 'Cup News', 'tournament_id' => $this->tournament->id]);

        $this->get(route('public.tournament', $this->tournament))
            ->assertOk()
            ->assertSee('Public News')
            ->assertSee('Cup News')
            ->assertDontSee('Secret Draft');

        $this->get(route('public.announcements'))
            ->assertOk()
            ->assertSee('Public News')
            ->assertSee('Cup News')
            ->assertDontSee('Secret Draft');
    }

    public function test_tournament_announcements_appear_only_on_that_tournament(): void
    {
        $other = Tournament::create([
            'name' => 'Other Cup', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);
        $this->announcement(['title' => 'Only For Other', 'tournament_id' => $other->id]);
        $this->announcement(['title' => 'For Everyone']);

        $this->get(route('public.tournament', $this->tournament))
            ->assertSee('For Everyone')
            ->assertDontSee('Only For Other');

        $this->get(route('public.announcements', ['tournament' => $this->tournament->id]))
            ->assertSee('For Everyone')
            ->assertDontSee('Only For Other');

        $this->get(route('public.tournament', $other))->assertSee('Only For Other');
    }

    public function test_manager_dashboard_shows_relevant_published_announcements(): void
    {
        $this->announcement(['title' => 'Manager Visible', 'tournament_id' => $this->tournament->id]);
        $this->announcement(['title' => 'Manager Draft', 'status' => 'draft', 'published_at' => null, 'tournament_id' => $this->tournament->id]);

        $this->actingAs($this->manager)
            ->withSession(['active_tournament_id' => $this->tournament->id])
            ->get(route('manager.dashboard'))
            ->assertOk()
            ->assertSee('Latest Announcements')
            ->assertSee('Manager Visible')
            ->assertDontSee('Manager Draft');
    }

    public function test_announcement_content_is_escaped(): void
    {
        $this->announcement(['title' => '<script>alert(1)</script>', 'body' => "<img src=x onerror=alert(2)>\nNext line"]);

        $this->get(route('public.announcements'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(2)>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(2)&gt;<br />', false);
    }

    public function test_public_announcements_are_paginated(): void
    {
        foreach (range(1, 12) as $i) {
            $this->announcement(['title' => "News {$i}", 'published_at' => now()->subMinutes(100 - $i)]);
        }

        $this->get(route('public.announcements'))
            ->assertOk()
            ->assertSee('News 12')
            ->assertDontSee('News 1<', false)
            ->assertSee('rel="next"', false);

        $this->get(route('public.announcements', ['page' => 2]))->assertOk()->assertSee('News 2');
    }

    /*
    | 4. Bracket guidance
    */

    public function test_bracket_page_explains_fixtures_and_scheduling(): void
    {
        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $this->tournament))
            ->assertOk()
            ->assertSee('How brackets work')
            ->assertSee('It does not schedule games.')
            ->assertSee('Schedule → Add Game')
            ->assertDontSee('every group game has a recorded result');

        $this->tournament->update(['tournament_format' => 'combination', 'group_count' => 2, 'qualifiers_per_group' => 1]);

        $this->actingAs($this->admin)->get(route('admin.tournaments.bracket', $this->tournament))
            ->assertSee('every group game has a recorded result');
    }

    /*
    | 5. Login throttling
    */

    public function test_login_is_throttled_after_five_failed_attempts(): void
    {
        $user = User::factory()->create(['role' => 'team_manager', 'email' => 'coach@example.com', 'password' => 'secret123']);
        RateLimiter::clear('login:coach@example.com|127.0.0.1');

        foreach (range(1, 5) as $attempt) {
            $this->from('/login')->post('/login', ['email' => 'coach@example.com', 'password' => 'wrong'])
                ->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        }

        // Even the correct password is refused while locked out.
        $this->from('/login')->post('/login', ['email' => 'coach@example.com', 'password' => 'secret123'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('email'));
        $this->assertGuest();

        // After a minute, a correct login works again.
        $this->travel(61)->seconds();
        $this->post('/login', ['email' => 'coach@example.com', 'password' => 'secret123'])
            ->assertRedirect(route('tournaments.index'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_successful_login_resets_the_failure_count(): void
    {
        $user = User::factory()->create(['role' => 'team_manager', 'email' => 'reset@example.com', 'password' => 'secret123']);

        foreach (range(1, 4) as $attempt) {
            $this->post('/login', ['email' => 'reset@example.com', 'password' => 'wrong']);
        }

        $this->post('/login', ['email' => 'reset@example.com', 'password' => 'secret123'])->assertRedirect(route('tournaments.index'));
        $this->post('/logout');

        // The counter was cleared, so another four failures are still allowed.
        foreach (range(1, 4) as $attempt) {
            $this->post('/login', ['email' => 'reset@example.com', 'password' => 'wrong'])
                ->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        }
    }

    public function test_one_locked_account_does_not_lock_others(): void
    {
        User::factory()->create(['role' => 'team_manager', 'email' => 'victim@example.com', 'password' => 'secret123']);
        $other = User::factory()->create(['role' => 'team_manager', 'email' => 'other@example.com', 'password' => 'secret123']);

        foreach (range(1, 6) as $attempt) {
            $this->post('/login', ['email' => 'victim@example.com', 'password' => 'wrong']);
        }

        $this->post('/login', ['email' => 'other@example.com', 'password' => 'secret123'])->assertRedirect(route('tournaments.index'));
        $this->assertAuthenticatedAs($other);
    }
}
