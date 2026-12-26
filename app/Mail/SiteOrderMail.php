<?php

namespace App\Mail;

use App\Services\SiteOrders\SiteOrderMailer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Mail to the owner of a self-service site: welcome, reminders, suspension. Same frame as MailManagerMail. */
final class SiteOrderMail extends Mailable
{
    /**
     * @param  array{title: string, name: string, paragraphs: list<string>, button: string|null, url: string|null, note: string|null}  $data
     */
    public function __construct(
        public readonly array $data,
        private readonly string $fromAddress,
        private readonly ?string $supportEmail = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddress, SiteOrderMailer::BRAND),
            replyTo: blank($this->supportEmail) ? [] : [new Address((string) $this->supportEmail, SiteOrderMailer::BRAND)],
            subject: $this->data['title'],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.site-order.html',
            text: 'mail.site-order.text',
            with: ['m' => $this->data + ['brand' => SiteOrderMailer::BRAND, 'supportEmail' => $this->supportEmail]],
        );
    }
}
