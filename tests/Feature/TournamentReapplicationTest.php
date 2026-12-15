<?php

namespace Tests\Feature;

use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Models\User;
use App\Support\TournamentApplications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A rejected manager application does not permanently block the manager:
 * they may apply again as a new pending application, with history kept.
 */
class TournamentReapplicationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Tournament $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager', 'name' => 'Rhea Reapply']);

        $this->tournament = Tournament::create([
            'name' => 'Second Chance Cup',
            'type' => 'inter_town',
            // Free by default: proof-of-payment rules are covered in test 7.
            'entry_fee' => 0,
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);

        $this->giveTeam($this->manager, $this->tournament);
    }

    private function apply(?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)->post(route('manager.open-tournaments.apply', $this->tournament));
    }

    private function reject(TournamentApplication $application, string $reason = 'Missing proof of payment')
    {
        return $this->actingAs($this->admin)->patch(route('admin.tournament-applications.reject', $application), ['admin_review_note' => $reason]);
    }

    private function latest(?User $manager = null): TournamentApplication
    {
        return TournamentApplications::latestApplication($manager ?? $this->manager, $this->tournament);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('receipt.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    public function test_1_first_application_is_pending(): void
    {
        $this->apply()->assertSessionHas('success');

        $this->assertSame('pending', TournamentApplication::sole()->status);
    }

    public function test_2_no_second_application_while_pending(): void
    {
        $this->apply();
        $this->apply()->assertSessionHas('error', TournamentApplications::DUPLICATE);

        // Also refused when calling the service directly (not just a hidden button).
        $this->assertSame([TournamentApplications::DUPLICATE], TournamentApplications::submit($this->manager, $this->tournament));
        $this->assertSame(1, TournamentApplication::count());
    }

    public function test_3_no_second_application_once_approved(): void
    {
        $this->apply();
        $this->actingAs($this->admin)->patch(route('admin.tournament-applications.approve', $this->latest()))->assertSessionHas('success');

        // Assigned managers are refused; the active approved application is also a duplicate.
        $this->apply()->assertSessionHas('error');
        $this->tournament->users()->detach($this->manager->id);
        $this->assertSame([TournamentApplications::DUPLICATE], TournamentApplications::submissionProblems($this->manager, $this->tournament));
        $this->assertSame(1, TournamentApplication::count());
    }

    public function test_4_to_6_reapplying_after_rejection_creates_a_new_pending_row_and_keeps_history(): void
    {
        $this->apply();
        $first = $this->latest();
        $this->reject($first)->assertSessionHas('success');

        $this->apply()->assertSessionHas('success');

        $second = $this->latest();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('pending', $second->status);
        $this->assertNull($second->admin_review_note);
        $this->assertNull($second->reviewed_at);

        // The rejected application is kept unchanged.
        $first->refresh();
        $this->assertSame('rejected', $first->status);
        $this->assertSame('Missing proof of payment', $first->admin_review_note);
        $this->assertSame(2, TournamentApplication::count());

        // The admin reviews the new one normally.
        $this->actingAs($this->admin)->patch(route('admin.tournament-applications.approve', $second))->assertSessionHas('success');
        $this->assertSame('approved', $second->fresh()->status);
        $this->assertTrue($this->tournament->users()->whereKey($this->manager->id)->exists());
        $this->assertSame('rejected', $first->fresh()->status);
    }

    public function test_7_paid_tournament_needs_a_proof_and_a_rejected_proof_must_be_replaced(): void
    {
        $this->tournament->forceFill(['entry_fee' => 300])->save();
        $team = $this->tournament->teams()->where('user_id', $this->manager->id)->first();

        // No proof yet: blocked.
        $this->apply()->assertSessionHas('error', TournamentApplications::NO_PROOF);
        $this->assertDatabaseCount('tournament_applications', 0);

        // Uploaded (pending review) is enough to apply; it is never auto-verified.
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()])
            ->assertSessionHas('success');
        $this->apply()->assertSessionHas('success');
        $this->assertSame('pending', TeamPayment::sole()->status, 'Uploading proof never verifies it.');

        // The admin rejects the proof and the application: reapplying is blocked until a new proof.
        $this->actingAs($this->admin)->patch(route('admin.payments.reject', TeamPayment::sole()), ['admin_note' => 'Blurry'])
            ->assertSessionHas('success');
        $this->reject($this->latest(), 'Proof rejected');
        $this->apply()->assertSessionHas('error', TournamentApplications::NO_PROOF);

        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()])
            ->assertSessionHas('success');
        $this->apply()->assertSessionHas('success');
        $this->assertSame('pending', $this->latest()->status);

        // The admin sees the new proof on the new application.
        $payment = TeamPayment::sole();
        $this->actingAs($this->admin)->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('<img src="'.route('payments.proof', $payment).'"', false)
            ->assertSee('Pending Verification');
    }

    public function test_apply_checklist_disables_the_button_until_a_proof_is_uploaded(): void
    {
        $this->tournament->forceFill(['entry_fee' => 300])->save();
        $team = $this->tournament->teams()->where('user_id', $this->manager->id)->first();
        $page = fn () => $this->actingAs($this->manager)->get(route('manager.open-tournaments.show', $this->tournament))->assertOk();

        $page()->assertSee('data-check-proof="missing"', false)
            ->assertSee('data-apply-disabled', false)
            ->assertSee(TournamentApplications::NO_PROOF)
            ->assertSee('href="#team-payment-'.$team->id.'"', false)
            ->assertDontSee('action="'.route('manager.open-tournaments.apply', $this->tournament).'"', false);

        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);

        $page()->assertSee('data-check-proof="ok"', false)
            ->assertDontSee('data-apply-disabled', false)
            ->assertSee('action="'.route('manager.open-tournaments.apply', $this->tournament).'"', false);
    }

    public function test_8_repeated_rejections_each_allow_a_new_application(): void
    {
        foreach (range(1, 3) as $round) {
            $this->apply()->assertSessionHas('success');
            $this->assertSame('pending', $this->latest()->status);
            $this->reject($this->latest(), "Reason {$round}")->assertSessionHas('success');
        }

        $this->apply()->assertSessionHas('success');

        $this->assertSame(4, TournamentApplication::count());
        $this->assertSame(3, TournamentApplication::where('status', 'rejected')->count());
        $this->assertSame(1, TournamentApplication::where('status', 'pending')->count());
    }

    public function test_9_other_managers_are_unaffected(): void
    {
        $other = User::factory()->create(['role' => 'team_manager']);
        $this->giveTeam($other, $this->tournament);

        $this->apply();
        $this->reject($this->latest());

        // The other manager applies independently, and their pending
        // application still blocks only their own duplicates.
        $this->apply($other)->assertSessionHas('success');
        $this->apply($other)->assertSessionHas('error', TournamentApplications::DUPLICATE);

        $this->apply()->assertSessionHas('success');

        $this->assertSame('pending', $this->latest($other)->status);
        $this->assertSame('pending', $this->latest()->status);
        $this->assertSame(1, TournamentApplication::where('user_id', $other->id)->count());
    }

    public function test_conflict_closed_applications_are_still_reopened_in_place(): void
    {
        $this->apply();
        $application = $this->latest();
        $application->forceFill(['status' => 'conflict'])->save();

        $this->apply()->assertSessionHas('success');

        $this->assertSame(1, TournamentApplication::count());
        $this->assertSame('pending', $application->fresh()->status);
    }

    public function test_manager_page_offers_apply_again_after_rejection(): void
    {
        $this->apply();
        $this->reject($this->latest(), 'Please upload a clearer receipt');

        $this->actingAs($this->manager)->get(route('manager.open-tournaments.show', $this->tournament))
            ->assertOk()
            ->assertSee('Application rejected')
            ->assertSee('Please upload a clearer receipt')
            ->assertSee('Apply again')
            ->assertSee('data-reapply', false);

        $this->apply();

        $this->actingAs($this->manager)->get(route('manager.open-tournaments.show', $this->tournament))
            ->assertOk()
            ->assertSee('Application pending')
            ->assertDontSee('Apply again');

        $this->actingAs($this->manager)->get(route('manager.open-tournaments.index'))
            ->assertOk()
            ->assertSee('Application pending');
    }

    public function test_manager_page_explains_why_reapplying_is_blocked(): void
    {
        $this->apply();
        $this->reject($this->latest());

        // A pending application elsewhere blocks reapplying for now.
        $elsewhere = Tournament::create([
            'name' => 'Elsewhere Cup', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addMonths(3)->toDateString(),
            'end_date' => Tournament::today()->addMonths(4)->toDateString(),
        ]);
        $this->giveTeam($this->manager, $elsewhere);
        $this->actingAs($this->manager)->post(route('manager.open-tournaments.apply', $elsewhere))->assertSessionHas('success');

        $this->actingAs($this->manager)->get(route('manager.open-tournaments.show', $this->tournament))
            ->assertOk()
            ->assertSee('You cannot apply again yet.')
            ->assertDontSee('data-reapply', false);
    }

    public function test_admin_page_separates_history_from_the_active_application(): void
    {
        $this->apply();
        $first = $this->latest();
        $this->reject($first, 'Proof was blurry');
        $this->apply();
        $second = $this->latest();

        $html = $this->actingAs($this->admin)->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('Earlier application (history).')
            ->assertSee('Reapplication')
            ->assertSee('follows 1 earlier application')
            ->assertSee('Last rejection reason: Proof was blurry')
            ->getContent();

        // The active application has the review buttons and team section;
        // the old rejected one does not.
        $this->assertStringContainsString('data-application="'.$second->id.'"', $html);
        $this->assertStringContainsString(route('admin.tournament-applications.approve', $second), $html);
        $this->assertStringNotContainsString(route('admin.tournament-applications.approve', $first), $html);
        $this->assertMatchesRegularExpression('/data-application="'.$first->id.'"\s+data-application-history/', $html);
        $this->assertSame(1, substr_count($html, 'data-applicant-team='));
    }
}
