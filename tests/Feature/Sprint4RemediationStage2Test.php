<?php

namespace Tests\Feature;

use App\Models\Bracket;
use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\User;
use App\Support\RosterRules;
use App\Support\TeamPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression tests for Sprint 4 audit findings #7–#10.
 */
class Sprint4RemediationStage2Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    private function paidTeam(): Team
    {
        $tournament = Tournament::create([
            'name' => 'Paid', 'type' => 'inter_zone', 'entry_fee' => 500,
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);

        return $this->giveTeam($this->manager, $tournament);
    }

    /*
    | #7 Payment files
    */

    public function test_resubmission_deletes_the_superseded_proof_after_commit(): void
    {
        $team = $this->paidTeam();

        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $payment = TeamPayment::sole();
        $first = $payment->proof_path;

        $this->actingAs($this->admin)->patch(route('admin.payments.reject', $payment), ['admin_note' => 'Blurry']);
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()])
            ->assertSessionHas('success');

        $second = $payment->fresh()->proof_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
    }

    public function test_a_failed_resubmission_keeps_the_existing_file(): void
    {
        $team = $this->paidTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $path = TeamPayment::sole()->proof_path;

        // Still pending: a resubmission is refused, nothing is replaced.
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()])
            ->assertSessionHas('error');

        Storage::disk('local')->assertExists($path);
        $this->assertSame($path, TeamPayment::sole()->proof_path);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_a_file_still_referenced_by_a_record_is_never_deleted(): void
    {
        $team = $this->paidTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $path = TeamPayment::sole()->proof_path;

        TeamPayments::deleteIfUnreferenced($path);
        Storage::disk('local')->assertExists($path);

        // Paths outside the proofs folder are ignored entirely.
        Storage::disk('local')->put('other/keep.txt', 'x');
        TeamPayments::deleteIfUnreferenced('other/keep.txt');
        TeamPayments::deleteIfUnreferenced('payment-proofs/../other/keep.txt');
        Storage::disk('local')->assertExists('other/keep.txt');
    }

    public function test_deleting_a_team_removes_its_proof_file(): void
    {
        $team = $this->paidTeam();
        $team->tournament->users()->attach($this->manager->id);
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $path = TeamPayment::sole()->proof_path;

        // A team with a payment record cannot be deleted from the workspace
        // (finalization fix #1): the record and file are both kept.
        $this->actingAs($this->manager)->post(route('tournaments.select', $team->tournament));
        $this->actingAs($this->manager)->delete(route('teams.destroy', $team))->assertSessionHas('error');
        $this->assertSame(1, TeamPayment::count());
        Storage::disk('local')->assertExists($path);

        // When a team row is deleted (e.g. by a database-level cascade path),
        // its proof file is still cleaned up after commit.
        $team->delete();

        $this->assertSame(0, TeamPayment::count());
        Storage::disk('local')->assertMissing($path);
    }

    /*
    | #8 Player UX
    */

    public function test_admin_rejected_player_sees_not_eligible_without_the_reason(): void
    {
        config(['brgyhoops.roster.min_players' => 1]);
        $tournament = Tournament::create([
            'name' => 'UX Cup', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);
        $tournament->users()->attach($this->manager->id);
        $team = $this->giveTeam($this->manager, $tournament);
        $team->forceFill(['application_status' => 'pending', 'replacement_deadline' => now()->addDay()])->save();
        $player = User::factory()->create(['role' => 'player']);
        $team->players()->attach($player->id, ['status' => 'approved']);

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $player->id]), ['rejection_reason' => 'Secret internal reason'])
            ->assertSessionHas('success');

        $this->actingAs($player)->post(route('player.tournaments.select'), ['tournament_id' => $tournament->id]);
        $this->actingAs($player)->get(route('player.teams.index'))
            ->assertOk()
            ->assertSee('Not eligible')
            ->assertDontSee('Secret internal reason');

        $this->actingAs($player)->post(route('player.teams.request', $team))
            ->assertSessionHas('error', 'You are not eligible for this team. An administrator removed you from its roster, so you cannot request to join it again. You may join a different team.');
    }

    /*
    | #9 Privacy
    */

    public function test_manager_facing_age_error_does_not_reveal_the_age(): void
    {
        $tournament = Tournament::create([
            'name' => 'Age Cup', 'type' => 'inter_zone', 'age_category' => 'junior', 'min_age' => 13, 'max_age' => 17,
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);
        $tournament->users()->attach($this->manager->id);
        $team = $this->giveTeam($this->manager, $tournament);
        $player = User::factory()->create(['role' => 'player', 'name' => 'Old Ollie', 'birthdate' => $tournament->start_date->copy()->subYears(15)]);
        $team->players()->attach($player->id, ['status' => 'pending']);
        $tournament->update(['max_age' => 14]);

        $response = $this->actingAs($this->manager)
            ->patch(route('manager.players.approve', ['team' => $team->id, 'playerId' => $player->id]));

        $error = session('error');
        $this->assertStringContainsString('Old Ollie does not meet this tournament\'s age requirement (Ages 13–14', $error);
        $this->assertStringNotContainsString('15', $error);
    }

    public function test_admin_review_still_shows_the_age(): void
    {
        $tournament = Tournament::create([
            'name' => 'Age Cup', 'type' => 'inter_zone', 'age_category' => 'junior', 'min_age' => 13, 'max_age' => 17,
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ]);
        $team = $this->giveTeam($this->manager, $tournament);
        $team->forceFill(['application_status' => 'pending'])->save();
        $player = User::factory()->create(['role' => 'player', 'birthdate' => $tournament->start_date->copy()->subYears(19)->subDays(3)]);
        $team->players()->attach($player->id, ['status' => 'approved']);

        $response = $this->actingAs($this->admin)->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Not age-eligible');

        $this->assertMatchesRegularExpression('/<td>\s*19\s/', $response->getContent());
    }

    /*
    | #10 Validation and bracket status
    */

    public function test_age_range_and_category_must_be_set_together(): void
    {
        $base = [
            'name' => 'Pair Cup', 'type' => 'inter_zone', ...$this->formatFields(),
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
        ];

        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $base + ['min_age' => 10, 'max_age' => 12])
            ->assertSessionHasErrors('age_category');
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $base + ['age_category' => 'midget'])
            ->assertSessionHasErrors(['min_age', 'max_age']);
        $this->assertSame(0, Tournament::count());

        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $base + ['age_category' => 'midget', 'min_age' => 10, 'max_age' => 12])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), array_merge($base, ['name' => 'Open Cup']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Tournament::count());
    }

    public function test_bracket_cannot_be_generated_for_a_completed_tournament(): void
    {
        $tournament = Tournament::create([
            'name' => 'Done Cup', 'type' => 'inter_zone', 'tournament_format' => 'single_elimination', 'finals_format' => 'single_game',
            'start_date' => Tournament::today()->subMonth()->toDateString(),
            'end_date' => Tournament::today()->subDay()->toDateString(),
        ]);
        foreach (range(1, 4) as $i) {
            $team = $this->giveTeam(User::factory()->create(['role' => 'team_manager']), $tournament);
            $team->forceFill(['application_status' => 'approved'])->save();
        }

        $this->actingAs($this->admin)->post(route('admin.tournaments.bracket.generate', $tournament))
            ->assertSessionHas('error', 'This tournament has already ended, so its bracket can no longer be generated.');

        $this->assertSame(0, Bracket::count());
    }
}
