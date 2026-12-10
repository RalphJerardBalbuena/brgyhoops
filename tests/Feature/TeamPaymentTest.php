<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\User;
use App\Support\TeamPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S4.3 entry fee and private proof of payment.
 */
class TeamPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $other;
    private Tournament $paid;
    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager']);
        $this->other = User::factory()->create(['role' => 'team_manager']);

        $this->paid = Tournament::create([
            'name' => 'Paid Cup',
            'type' => 'inter_barangay',
            'entry_fee' => 1500,
            'start_date' => Tournament::today()->addMonth()->toDateString(),
            'end_date' => Tournament::today()->addMonths(2)->toDateString(),
        ]);

        $this->team = $this->giveTeam($this->manager, $this->paid);
    }

    private function upload(?User $as = null, ?UploadedFile $file = null, ?Team $team = null)
    {
        return $this->actingAs($as ?? $this->manager)->post(
            route('manager.teams.payment.store', $team ?? $this->team),
            ['proof' => $file ?? $this->image('receipt.png')]
        );
    }

    /**
     * A real (tiny) image file of the type matching the extension, padded to
     * the given size. Built from bytes so the tests do not need GD.
     */
    private function image(string $name, int $kilobytes = 0): UploadedFile
    {
        $bytes = match (pathinfo($name, PATHINFO_EXTENSION)) {
            'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
            'jpg', 'jpeg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='),
            'webp' => base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA='),
        };

        if ($kilobytes > 0) {
            $bytes .= str_repeat("\0", max(0, $kilobytes * 1024 - strlen($bytes)));
        }

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function pendingTeamReadyForApproval(): void
    {
        $this->team->forceFill(['application_status' => 'pending', 'applied_at' => now()])->save();
        $this->fillRoster($this->team);
    }

    public function test_admin_sets_entry_fee_and_blank_means_free(): void
    {
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), [
            'name' => 'Fee Cup', 'type' => 'inter_zone', ...$this->formatFields(),
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addWeeks(2)->toDateString(),
            'entry_fee' => '2500.50',
        ])->assertRedirect(route('admin.tournaments.index'));

        $this->assertSame('₱2,500.50', Tournament::where('name', 'Fee Cup')->first()->formattedEntryFee());

        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), [
            'name' => 'Free Cup', 'type' => 'inter_zone', ...$this->formatFields(),
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addWeeks(2)->toDateString(),
            'entry_fee' => '',
        ]);

        $free = Tournament::where('name', 'Free Cup')->first();
        $this->assertFalse($free->requiresPayment());
        $this->assertSame('Free', $free->formattedEntryFee());

        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), [
            'name' => 'Bad Fee', 'type' => 'inter_zone', ...$this->formatFields(),
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addWeeks(2)->toDateString(),
            'entry_fee' => '-5',
        ])->assertSessionHasErrors('entry_fee');
    }

    public function test_manager_uploads_proof_to_private_storage(): void
    {
        $this->upload()->assertSessionHas('success');

        $payment = TeamPayment::sole();
        $this->assertSame('pending', $payment->status);
        $this->assertSame('Pending Verification', $payment->statusLabel());
        $this->assertSame($this->manager->id, $payment->submitted_by);
        $this->assertSame('1500.00', $payment->amount);
        $this->assertStringStartsWith('payment-proofs/' . $this->paid->id . '/', $payment->proof_path);
        $this->assertStringNotContainsString('receipt', $payment->proof_path);

        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertArrayNotHasKey('proof_path', $payment->toArray());
    }

    public function test_proof_must_be_an_allowed_image_up_to_5mb(): void
    {
        $this->upload(file: UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf'))->assertSessionHasErrors('proof');
        $this->upload(file: UploadedFile::fake()->create('proof.gif', 100, 'image/gif'))->assertSessionHasErrors('proof');
        $this->upload(file: UploadedFile::fake()->create('evil.php', 10, 'text/x-php'))->assertSessionHasErrors('proof');
        $this->upload(file: $this->image('big.png', 5121))->assertSessionHasErrors('proof');
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $this->team), [])->assertSessionHasErrors('proof');

        $this->assertDatabaseCount('team_payments', 0);

        foreach (['a.jpg', 'b.jpeg', 'c.webp'] as $name) {
            $team = $this->giveTeam(User::factory()->create(['role' => 'team_manager']), $this->paid);
            $this->upload($team->manager, $this->image($name, 5000), $team)->assertSessionHas('success');
        }

        $this->assertDatabaseCount('team_payments', 3);
    }

    public function test_only_the_teams_manager_can_upload(): void
    {
        $this->upload($this->other)->assertForbidden();
        $this->upload(User::factory()->create(['role' => 'player']))->assertForbidden();
        $this->upload($this->admin)->assertForbidden();

        $this->assertDatabaseCount('team_payments', 0);
    }

    public function test_free_tournament_needs_no_proof(): void
    {
        $free = Tournament::create(['name' => 'Free', 'type' => 'inter_zone',
            'start_date' => Tournament::today()->addWeek()->toDateString(), 'end_date' => Tournament::today()->addWeeks(2)->toDateString()]);
        $team = $this->giveTeam($this->manager, $free);

        $this->upload(team: $team)->assertSessionHas('error');
        $this->assertNull(TeamPayments::approvalProblem($team));
        $this->assertDatabaseCount('team_payments', 0);
    }

    public function test_no_duplicate_submission_while_pending_or_approved(): void
    {
        $this->upload()->assertSessionHas('success');
        $this->upload()->assertSessionHas('error');

        TeamPayment::query()->update(['status' => 'approved']);
        $this->upload()->assertSessionHas('error');

        $this->assertDatabaseCount('team_payments', 1);
    }

    public function test_proof_is_viewable_only_by_admin_and_the_teams_manager(): void
    {
        $this->upload();
        $payment = TeamPayment::sole();

        $this->actingAs($this->admin)->get(route('payments.proof', $payment))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->manager)->get(route('payments.proof', $payment))->assertOk();
        $this->actingAs($this->other)->get(route('payments.proof', $payment))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'player']))->get(route('payments.proof', $payment))->assertForbidden();
    }

    public function test_guests_cannot_view_proof(): void
    {
        $this->upload();
        $payment = TeamPayment::sole();
        auth()->logout();

        $this->get(route('payments.proof', $payment))->assertRedirect('/login');
    }

    public function test_admin_approves_or_rejects_with_reason_and_manager_resubmits(): void
    {
        $this->upload();
        $payment = TeamPayment::sole();

        $this->actingAs($this->admin)
            ->patch(route('admin.payments.reject', $payment), ['admin_note' => ''])
            ->assertSessionHasErrors('admin_note');

        $this->actingAs($this->admin)
            ->patch(route('admin.payments.reject', $payment), ['admin_note' => 'Blurry receipt'])
            ->assertSessionHas('success');

        $payment->refresh();
        $this->assertSame('rejected', $payment->status);
        $this->assertSame($this->admin->id, $payment->reviewed_by);

        // Manager sees the reason and can resubmit (same row, back to pending).
        $this->actingAs($this->manager)
            ->get(route('manager.open-tournaments.show', $this->paid))
            ->assertSee('Blurry receipt');

        $this->upload()->assertSessionHas('success');
        $payment->refresh();
        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->admin_note);
        $this->assertDatabaseCount('team_payments', 1);

        $this->actingAs($this->admin)->patch(route('admin.payments.approve', $payment))->assertSessionHas('success');
        $this->assertSame('approved', $payment->fresh()->status);

        // Already reviewed.
        $this->actingAs($this->admin)->patch(route('admin.payments.reject', $payment), ['admin_note' => 'x'])->assertSessionHas('error');
    }

    public function test_managers_cannot_review_payments(): void
    {
        $this->upload();
        $payment = TeamPayment::sole();

        $this->actingAs($this->manager)->patch(route('admin.payments.approve', $payment))->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_paid_team_cannot_be_approved_until_payment_is_verified(): void
    {
        $this->pendingTeamReadyForApproval();

        $this->actingAs($this->admin)
            ->patch(route('admin.team-applications.approve', $this->team))
            ->assertSessionHas('error');
        $this->assertSame('pending', $this->team->fresh()->application_status);

        $this->upload();
        $this->actingAs($this->admin)->patch(route('admin.team-applications.approve', $this->team))->assertSessionHas('error');

        $this->actingAs($this->admin)->patch(route('admin.payments.approve', TeamPayment::sole()));
        $this->actingAs($this->admin)->patch(route('admin.team-applications.approve', $this->team))->assertSessionHas('success');

        $this->assertSame('approved', $this->team->fresh()->application_status);
    }

    public function test_admin_review_page_shows_payment_but_public_page_does_not(): void
    {
        $this->pendingTeamReadyForApproval();
        $this->upload();
        $payment = TeamPayment::sole();

        $this->actingAs($this->admin)
            ->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('Pending Verification')
            ->assertSee(route('payments.proof', $payment));

        auth()->logout();
        $this->get(route('public.tournament', $this->paid))
            ->assertOk()
            ->assertSee('₱1,500.00')
            ->assertDontSee(route('payments.proof', $payment))
            ->assertDontSee($payment->proof_path);
    }
}
