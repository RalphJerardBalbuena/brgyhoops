<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_table_matches_laravels_broker_schema(): void
    {
        $this->assertSame('password_reset_tokens', config('auth.passwords.users.table'));
        $this->assertTrue(Schema::hasColumns('password_reset_tokens', [
            'email',
            'token',
            'created_at',
        ]));
    }

    public function test_reset_link_requires_a_valid_email_address(): void
    {
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'not-an-email'])
            ->assertSessionHasErrors('email');
    }

    public function test_user_can_request_a_link_reset_password_and_sign_in_with_it_once(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'team_manager']);

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('success', AuthController::RESET_LINK_NEUTRAL_MESSAGE);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $this->assertNotNull($token);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Confirm New Password')
            ->assertSee('name="token" value="'.$token.'"', false)
            ->assertSee('name="email"', false);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertRedirect(route('login'))
            ->assertSessionHas('success', __('passwords.reset'));

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'new-secure-password',
        ])->assertRedirect(route('tournaments.index'));
    }

    public function test_invalid_and_expired_tokens_cannot_reset_password(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $user->email]);

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        $password = $user->password;
        $payload = [
            'email' => $user->email,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ];

        $this->from(route('password.reset', ['token' => 'invalid-token', 'email' => $user->email]))
            ->post(route('password.update'), $payload + ['token' => 'invalid-token'])
            ->assertSessionHasErrors('email');

        $this->travel(61)->minutes();

        $this->from(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->post(route('password.update'), $payload + ['token' => $token])
            ->assertSessionHasErrors('email');

        $this->assertSame($password, $user->fresh()->password);
    }

    public function test_reset_form_rejects_short_or_unconfirmed_passwords(): void
    {
        $this->post(route('password.update'), [
            'token' => 'some-token',
            'email' => 'player@example.com',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])->assertSessionHasErrors(['password']);
    }

    public function test_unknown_email_gets_the_same_neutral_response_and_nothing_is_sent(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'someone@brgyhoops.test']);

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'nobody@brgyhoops.test'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', AuthController::RESET_LINK_NEUTRAL_MESSAGE);

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'nobody@brgyhoops.test']);
    }

    public function test_per_account_throttle_is_silent_and_sends_only_one_link(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach ([1, 2] as $attempt) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $user->email])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success', AuthController::RESET_LINK_NEUTRAL_MESSAGE);
        }

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_forgot_password_requests_are_rate_limited_per_ip(): void
    {
        Notification::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('password.email'), ['email' => "user{$i}@brgyhoops.test"])
                ->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => 'user6@brgyhoops.test'])
            ->assertStatus(429);
    }

    public function test_reset_password_submissions_are_rate_limited_per_ip(): void
    {
        $payload = [
            'token' => 'invalid-token',
            'email' => 'player@brgyhoops.test',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ];

        for ($i = 1; $i <= 10; $i++) {
            $this->post(route('password.update'), $payload)->assertSessionHasErrors('email');
        }

        $this->post(route('password.update'), $payload)->assertStatus(429);
    }

    public function test_mail_failure_is_reported_and_the_response_stays_neutral(): void
    {
        Exceptions::fake();
        Password::shouldReceive('sendResetLink')
            ->once()
            ->andThrow(new RuntimeException('Resend rejected the request'));

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'player@brgyhoops.test'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', AuthController::RESET_LINK_NEUTRAL_MESSAGE);

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Resend rejected the request');
    }

    public function test_forged_host_header_does_not_change_the_reset_link(): void
    {
        Notification::fake();
        AppServiceProvider::useCanonicalUrls(app('url'), 'https://brgyhoops.test');
        $user = User::factory()->create();

        // The request arrives with Host: evil.example over plain http.
        $this->post('http://evil.example/forgot-password', ['email' => $user->email])
            ->assertRedirect();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $link = $notification->toMail($user)->actionUrl;

            return str_starts_with($link, 'https://brgyhoops.test/reset-password/')
                && ! str_contains($link, 'evil.example');
        });
    }

    public function test_without_canonical_urls_the_link_would_follow_the_forged_host(): void
    {
        // Control case: proves the test above exercises a real attack path.
        Notification::fake();
        $user = User::factory()->create();

        $this->post('http://evil.example/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification): bool => str_starts_with($notification->toMail($user)->actionUrl, 'http://evil.example/'));
    }

    public function test_production_boot_forces_urls_from_app_url_over_https(): void
    {
        config(['app.url' => 'https://brgyhoops.test/']);
        $this->app['env'] = 'production';

        try {
            (new AppServiceProvider($this->app))->boot();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame('https://brgyhoops.test/login', route('login'));
    }
}
