<?php

namespace App\Services\MailCustomers;

use App\Mail\MailManagerMail;
use App\Models\PlatformMailSetting;
use App\Services\Mail\PlatformOpsMailer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends a MailManagerMail over Plane's platform mail, from a queue worker. The link in it is
 * never logged.
 */
final class MailManagerMailer
{
    public function __construct(private readonly PlatformOpsMailer $mailer) {}

    public function ready(): bool
    {
        return PlatformMailSetting::current()->isReady();
    }

    /**
     * @param  array{title: string, name: string|null, text: string, button: string, url: string, note: string}  $data
     */
    public function send(string $to, array $data, string $kind): void
    {
        $settings = PlatformMailSetting::current();
        $this->mailer->useRuntimeMailer($settings);

        try {
            Mail::mailer('platform_ops')->to($to)->send(new MailManagerMail($data, (string) $settings->from_address));
        } catch (Throwable $exception) {
            Log::warning('mail_manager.mail_failed', [
                'kind' => $kind,
                'error' => mb_substr($this->mailer->redact($exception), 0, 300),
            ]);

            throw $exception;
        }
    }
}
