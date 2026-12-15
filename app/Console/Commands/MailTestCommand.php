<?php

namespace App\Console\Commands;

use App\Mail\TestEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one test email through the default mailer to verify delivery.
 *
 * Unlike App\Support\SafeNotifier, this does not swallow errors: it prints
 * the full exception and exits non-zero, so a misconfigured provider is
 * visible immediately. It never prints secret values.
 */
class MailTestCommand extends Command
{
    protected $signature = 'mail:test {to : Address to send the test email to}';

    protected $description = 'Send a test email through the configured default mailer';

    public function handle(): int
    {
        $to = (string) $this->argument('to');
        $mailer = (string) config('mail.default');
        $fromAddress = (string) config('mail.from.address');
        $fromName = (string) config('mail.from.name');

        $this->line("Mailer: {$mailer}");
        $this->line("From:   {$fromName} <{$fromAddress}>");
        $this->line("To:     {$to}");

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("\"{$to}\" is not a valid email address.");

            return self::FAILURE;
        }

        if (self::isPlaceholderAddress($fromAddress)) {
            $this->error('MAIL_FROM_ADDRESS is still an example.com placeholder. Set it to an address on your verified sending domain, then run `php artisan optimize`.');

            return self::FAILURE;
        }

        if ($mailer === 'resend' && blank(config('services.resend.key'))) {
            $this->error('MAIL_MAILER is "resend" but RESEND_API_KEY is not set. Add it to .env, then run `php artisan optimize`.');

            return self::FAILURE;
        }

        if (in_array($mailer, ['log', 'array'], true)) {
            $this->warn("The \"{$mailer}\" mailer does not deliver email; the message will only be "
                .($mailer === 'log' ? 'written to storage/logs/laravel.log.' : 'kept in memory.'));
        }

        try {
            Mail::to($to)->send(new TestEmail($mailer));
        } catch (Throwable $exception) {
            $this->error('Sending failed: '.get_class($exception).': '.$exception->getMessage());

            for ($previous = $exception->getPrevious(); $previous; $previous = $previous->getPrevious()) {
                $this->error('Caused by: '.get_class($previous).': '.$previous->getMessage());
            }

            return self::FAILURE;
        }

        $this->info(in_array($mailer, ['log', 'array'], true)
            ? 'Test email handed to the mailer (not delivered).'
            : "Test email sent to {$to}. Check the inbox (and spam folder).");

        return self::SUCCESS;
    }

    /**
     * Whether the sender is still the Laravel default / an example.com address.
     */
    private static function isPlaceholderAddress(string $address): bool
    {
        $address = strtolower(trim($address));

        return $address === '' || str_ends_with($address, '@example.com');
    }
}
