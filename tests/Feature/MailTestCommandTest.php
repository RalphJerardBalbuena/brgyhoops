<?php

namespace Tests\Feature;

use App\Mail\TestEmail;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * `php artisan mail:test {to}`: verifies production email delivery.
 */
class MailTestCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'resend',
            'mail.from.address' => 'noreply@brgyhoops.test',
            'mail.from.name' => 'BrgyHoops',
            'services.resend.key' => 'test-key-not-real',
            'app.url' => 'https://brgyhoops.test',
        ]);
    }

    public function test_it_sends_a_test_email_through_the_default_mailer(): void
    {
        Mail::fake();

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('Mailer: resend')
            ->expectsOutputToContain('From:   BrgyHoops <noreply@brgyhoops.test>')
            ->expectsOutputToContain('Test email sent to coach@brgyhoops.test.')
            ->doesntExpectOutputToContain('test-key-not-real')
            ->assertExitCode(0);

        Mail::assertSent(TestEmail::class, function (TestEmail $mail) {
            return $mail->hasTo('coach@brgyhoops.test')
                && $mail->mailerName === 'resend'
                && $mail->hasSubject('BrgyHoops: Test email');
        });
        Mail::assertSentCount(1);
    }

    public function test_the_test_email_uses_the_branded_template_and_app_url(): void
    {
        $html = (new TestEmail('resend'))->render();

        $this->assertStringContainsString('Email delivery is working', $html);
        $this->assertStringContainsString('https://brgyhoops.test', $html);
        $this->assertStringContainsString('resend', $html);
    }

    public function test_it_refuses_while_the_sender_is_the_example_com_default(): void
    {
        Mail::fake();
        config(['mail.from.address' => 'hello@example.com']);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('MAIL_FROM_ADDRESS is still an example.com placeholder.')
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_any_example_com_sender_is_refused(): void
    {
        Mail::fake();
        config(['mail.from.address' => 'Noreply@Example.com']);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_it_rejects_an_invalid_recipient(): void
    {
        Mail::fake();

        $this->artisan('mail:test', ['to' => 'not-an-email'])
            ->expectsOutputToContain('"not-an-email" is not a valid email address.')
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_it_fails_when_resend_is_selected_without_an_api_key(): void
    {
        Mail::fake();
        config(['services.resend.key' => null]);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('RESEND_API_KEY is not set')
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_smtp_mailer_does_not_require_a_resend_api_key(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'brgyhoops.sender@gmail.com',
            'services.resend.key' => null,
        ]);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('Mailer: smtp')
            ->doesntExpectOutputToContain('RESEND_API_KEY')
            ->expectsOutputToContain('Test email sent to coach@brgyhoops.test.')
            ->assertExitCode(0);

        Mail::assertSent(TestEmail::class, fn (TestEmail $mail) => $mail->mailerName === 'smtp');
    }

    public function test_smtp_mailer_still_refuses_an_example_com_sender(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'hello@example.com',
            'services.resend.key' => null,
        ]);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('MAIL_FROM_ADDRESS is still an example.com placeholder.')
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_delivery_errors_are_printed_and_exit_non_zero(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(
            new RuntimeException('Resend rejected the request: domain is not verified', 0, new RuntimeException('HTTP 403'))
        );

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('Sending failed: RuntimeException: Resend rejected the request: domain is not verified')
            ->expectsOutputToContain('Caused by: RuntimeException: HTTP 403')
            ->assertExitCode(1);
    }

    public function test_the_log_mailer_warns_that_nothing_is_delivered(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);

        $this->artisan('mail:test', ['to' => 'coach@brgyhoops.test'])
            ->expectsOutputToContain('The "log" mailer does not deliver email')
            ->expectsOutputToContain('Test email handed to the mailer (not delivered).')
            ->assertExitCode(0);

        Mail::assertSent(TestEmail::class);
    }
}
