<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Diagnostic email sent by `php artisan mail:test`.
 *
 * Uses the same branded templates as BrgyHoopsNotification so a successful
 * test also proves the real email layout renders. Not queued.
 */
class TestEmail extends Mailable
{
    public function __construct(
        public readonly string $mailerName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'BrgyHoops: Test email');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.notification',
            text: 'emails.notification-text',
            with: [
                'heading' => 'Email delivery is working',
                'greeting' => 'Hi there,',
                'lines' => [
                    'This is a test email from BrgyHoops. If you can read it, the server can send email.',
                ],
                'details' => [
                    'Mailer' => $this->mailerName,
                    'Sent at' => now()->timezone(config('app.tournament_timezone', 'Asia/Manila'))->format('M d, Y h:i A').' (PHT)',
                ],
                'actionText' => 'Open BrgyHoops',
                'actionUrl' => config('app.url'),
                'outro' => ['No action is needed.'],
            ],
        );
    }
}
