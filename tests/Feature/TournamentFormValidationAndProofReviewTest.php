<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tournament form validation feedback, and payment proof review on the
 * admin manager-application and team-application pages.
 */
class TournamentFormValidationAndProofReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->manager = User::factory()->create(['role' => 'team_manager', 'name' => 'Mara Manager']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Valid Cup',
            'type' => 'inter_town',
            'tournament_format' => 'single_elimination',
            'finals_format' => 'single_game',
            'start_date' => Tournament::today()->addWeek()->toDateString(),
            'end_date' => Tournament::today()->addMonth()->toDateString(),
            'description' => 'Keep me',
            'entry_fee' => '250',
        ], $overrides);
    }

    /*
    | Tournament form validation
    */

    public function test_create_and_edit_forms_opt_into_client_validation_with_matching_rules(): void
    {
        $tournament = Tournament::create($this->payload());

        foreach ([route('admin.tournaments.create'), route('admin.tournaments.edit', $tournament)] as $url) {
            $this->actingAs($this->admin)->get($url)
                ->assertOk()
                ->assertSee('data-validate data-validate-message="Please complete all required fields before saving the tournament."', false)
                ->assertSee('<select id="type" name="type" required>', false)
                ->assertSee('<select id="tournament_format" name="tournament_format" required>', false)
                ->assertSee('<select id="finals_format" name="finals_format" required>', false)
                ->assertSee('data-required-if="tournament_format=combination"', false)
                ->assertSee('data-required-with="min_age,max_age"', false)
                ->assertSee('data-gte="min_age"', false)
                ->assertSee('required data-after-or-equal="start_date"', false)
                ->assertSee('Fields marked * are required.')
                ->assertSee('js/brgyhoops-ui.js', false);
        }
    }

    public function test_a_complete_form_creates_the_tournament(): void
    {
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $this->payload())
            ->assertRedirect(route('admin.tournaments.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Tournament::count());
    }

    public function test_a_missing_dropdown_is_reported_by_name_and_input_is_kept(): void
    {
        $this->actingAs($this->admin)
            ->from(route('admin.tournaments.create'))
            ->post(route('admin.tournaments.store'), $this->payload(['tournament_format' => '']))
            ->assertRedirect(route('admin.tournaments.create'))
            ->assertSessionHasErrors(['tournament_format' => 'The tournament format field is required.']);

        $this->assertSame(0, Tournament::count());

        $html = $this->actingAs($this->admin)->get(route('admin.tournaments.create'))
            ->assertOk()
            ->assertSee('data-toast-message="The tournament format field is required."', false)
            ->assertSee('<div class="field-error">The tournament format field is required.</div>', false)
            // The rest of the admin's input is preserved.
            ->assertSee('value="Valid Cup"', false)
            ->assertSee('<option value="inter_town" selected', false)
            ->assertSee('Keep me')
            ->getContent();

        $this->assertMatchesRegularExpression('/<div class="field[^"]*has-error[^"]*">\s*<label for="tournament_format"/', $html);
    }

    public function test_multiple_missing_fields_are_all_highlighted(): void
    {
        $this->actingAs($this->admin)
            ->from(route('admin.tournaments.create'))
            ->post(route('admin.tournaments.store'), $this->payload([
                'type' => '',
                'tournament_format' => 'combination',
                'group_count' => '',
                'qualifiers_per_group' => '',
                'end_date' => '',
            ]))
            ->assertSessionHasErrors([
                'type' => 'The tournament type field is required.',
                'group_count' => 'The number of groups field is required when tournament format is combination.',
                'qualifiers_per_group' => 'The qualifiers per group field is required when tournament format is combination.',
                'end_date' => 'The end date field is required.',
            ]);

        $html = $this->actingAs($this->admin)->get(route('admin.tournaments.create'))
            ->assertOk()
            ->assertSee('data-toast-message="Please fix the 4 highlighted fields and try again."', false)
            ->assertSee('<option value="combination" selected', false)
            ->getContent();

        foreach (['type', 'group_count', 'qualifiers_per_group', 'end_date'] as $field) {
            $this->assertMatchesRegularExpression('/<div class="field[^"]*has-error[^"]*">\s*<label for="' . $field . '"/', $html, "{$field} should be highlighted");
        }
    }

    public function test_server_rules_are_unchanged_for_optional_fields(): void
    {
        // Optional fields stay optional: no venue, fee, rules, age or description.
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $this->payload([
            'description' => '', 'entry_fee' => '',
        ]))->assertSessionHasNoErrors();

        // Ordering checks still run on the server.
        $this->actingAs($this->admin)->post(route('admin.tournaments.store'), $this->payload([
            'name' => 'Backwards', 'start_date' => '2026-12-10', 'end_date' => '2026-12-01',
        ]))->assertSessionHasErrors(['end_date' => 'The end date field must be a date after or equal to start date.']);
    }

    /*
    | Payment proof review
    */

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('receipt.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    /** An open, paid tournament where the manager has a team and a pending application. */
    private function applicantWithTeam(int $fee = 500): array
    {
        $tournament = Tournament::create($this->payload(['name' => 'Paid Open Cup', 'entry_fee' => $fee]));
        $team = $this->giveTeam($this->manager, $tournament);
        $team->forceFill(['name' => 'Mara Mavericks'])->save();
        $application = $tournament->applications()->create(['user_id' => $this->manager->id]);

        return [$tournament, $team, $application];
    }

    public function test_manager_application_review_shows_image_proof_preview(): void
    {
        [$tournament, $team] = $this->applicantWithTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()])
            ->assertSessionHas('success');
        $payment = TeamPayment::sole();
        $proofUrl = route('payments.proof', $payment);

        $this->actingAs($this->admin)->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('Mara Manager')
            ->assertSee('Mara Mavericks')
            ->assertSee('Paid Open Cup')
            ->assertSee('Pending Verification')
            ->assertSee('<img src="' . $proofUrl . '" alt="Proof of payment submitted by Mara Mavericks"', false)
            ->assertSee('data-dialog-open="proof-dialog-' . $team->id . '"', false)
            ->assertSee('<dialog id="proof-dialog-' . $team->id . '"', false)
            ->assertSee('Open image in new tab')
            ->assertSee(route('admin.payments.approve', $payment), false)
            ->assertDontSee($payment->proof_path);

        // Uploading did not verify the payment or approve anything.
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', TournamentApplication::sole()->status);
        $this->assertSame('draft', $team->fresh()->application_status);
    }

    public function test_team_application_review_shows_the_same_preview(): void
    {
        [, $team] = $this->applicantWithTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $team->forceFill(['application_status' => 'pending', 'applied_at' => now()])->save();

        $this->actingAs($this->admin)->get(route('admin.team-applications.index'))
            ->assertOk()
            ->assertSee('<img src="' . route('payments.proof', TeamPayment::sole()) . '"', false)
            ->assertSee('Click to enlarge');
    }

    public function test_missing_proof_is_obvious_and_shows_no_image(): void
    {
        $this->applicantWithTeam();

        $this->actingAs($this->admin)->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('No proof of payment uploaded.')
            ->assertSee('data-payment-missing', false)
            ->assertDontSee('/payments/', false)
            ->assertDontSee('data-dialog-open', false);
    }

    public function test_free_tournament_says_no_proof_is_required(): void
    {
        $this->applicantWithTeam(0);

        $this->actingAs($this->admin)->get(route('admin.tournament-applications.index'))
            ->assertOk()
            ->assertSee('Free tournament: no proof of payment is required.')
            ->assertDontSee('No proof of payment uploaded.');
    }

    public function test_verifying_from_the_manager_application_page_returns_there(): void
    {
        [, $team, $application] = $this->applicantWithTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $payment = TeamPayment::sole();

        $this->actingAs($this->admin)
            ->from(route('admin.tournament-applications.index'))
            ->patch(route('admin.payments.approve', $payment))
            ->assertRedirect(route('admin.tournament-applications.index'))
            ->assertSessionHas('success', 'Payment verified.');

        $this->assertSame('approved', $payment->fresh()->status);

        // The manager's application is still reviewed separately.
        $this->assertSame('pending', $application->fresh()->status);
        $this->actingAs($this->admin)->patch(route('admin.tournament-applications.approve', $application))->assertSessionHas('success');
        $this->assertSame('approved', $application->fresh()->status);
    }

    public function test_rejecting_a_manager_application_still_works(): void
    {
        [, , $application] = $this->applicantWithTeam();

        $this->actingAs($this->admin)
            ->patch(route('admin.tournament-applications.reject', $application), ['admin_review_note' => 'Incomplete'])
            ->assertSessionHas('success');

        $this->assertSame('rejected', $application->fresh()->status);
    }

    public function test_proof_file_access_is_restricted(): void
    {
        [, $team] = $this->applicantWithTeam();
        $this->actingAs($this->manager)->post(route('manager.teams.payment.store', $team), ['proof' => $this->png()]);
        $payment = TeamPayment::sole();
        $url = route('payments.proof', $payment);

        $this->actingAs($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'inline; filename="payment-proof-' . $payment->id . '"');

        $this->actingAs($this->manager)->get($url)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'team_manager']))->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'player']))->get($url)->assertForbidden();

        auth()->logout();
        $this->get($url)->assertRedirect('/login');

        // The private file is not reachable through the public disk.
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_tampered_paths_and_types_are_never_served(): void
    {
        [, $team] = $this->applicantWithTeam();
        Storage::disk('local')->put('secret.txt', 'top secret');
        Storage::disk('local')->put('payment-proofs/1/ok.png', 'x');

        $payment = new TeamPayment();
        $payment->forceFill([
            'team_id' => $team->id, 'tournament_id' => $team->tournament_id, 'amount' => 500,
            'proof_path' => 'payment-proofs/../secret.txt', 'proof_mime' => 'image/png', 'status' => 'pending',
        ])->save();

        $this->actingAs($this->admin)->get(route('payments.proof', $payment))->assertNotFound();

        $payment->forceFill(['proof_path' => 'secret.txt'])->save();
        $this->actingAs($this->admin)->get(route('payments.proof', $payment))->assertNotFound();

        // A non-image content type is refused even for a valid path.
        $payment->forceFill(['proof_path' => 'payment-proofs/1/ok.png', 'proof_mime' => 'text/html'])->save();
        $this->actingAs($this->admin)->get(route('payments.proof', $payment))->assertNotFound();
    }
}
