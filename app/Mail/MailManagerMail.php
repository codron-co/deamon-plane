<?php

namespace App\Mail;

use App\Services\Comail\ComailWelcome;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Invitation and password mail for the people of the customer host: one sentence, one button.
 * Same frame as ComailWelcomeMail (table layout, inline CSS, dark mode) plus a plain-text part.
 */
final class MailManagerMail extends Mailable
{
    /**
     * @param  array{title: string, name: string|null, text: string, button: string, url: string, note: string}  $data
     */
    public function __construct(
        public readonly array $data,
        private readonly string $fromAddress,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddress, 'CodRon'),
            replyTo: [new Address(ComailWelcome::SUPPORT_EMAIL, 'CodRon Destek')],
            subject: $this->data['title'],
        );
    }

    public function content(): Content
    {
        $base = rtrim((string) config('app.url'), '/');

        return new Content(
            view: 'mail.mail-manager.html',
            text: 'mail.mail-manager.text',
            with: ['m' => $this->data + [
                'logoUrl' => $base.'/brand/codron/logo.png',
                'darkLogoUrl' => $base.'/brand/codron/logo-white.png',
                'supportEmail' => ComailWelcome::SUPPORT_EMAIL,
            ]],
        );
    }
}
