<?php

namespace App\Jobs;

use App\Services\MailCustomers\MailManagerMailer;
use App\Services\MailCustomers\MailManagers;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "Şifremi unuttum" for a customer's manager. Dispatched for any address typed on the page; the
 * link is made here, in the worker, and only when somebody with that address can sign in.
 */
class SendMailManagerResetJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(private readonly string $email) {}

    public function handle(MailManagers $managers, MailManagerMailer $mailer): void
    {
        if (! $mailer->ready()) {
            return;
        }
        $reset = $managers->createReset($this->email);
        if ($reset === null) {
            return;
        }

        $mailer->send((string) $reset['manager']->email, [
            'title' => 'Şifrenizi yenileyin',
            'name' => $reset['manager']->name,
            'text' => 'E-posta yönetimi ekranındaki şifreniz için yenileme istendi. Yeni şifrenizi aşağıdaki bağlantıdan belirleyin.',
            'button' => 'Yeni şifre belirle',
            'url' => $reset['url'],
            'note' => 'Bağlantı 1 saat geçerlidir ve bir kez kullanılır. İsteği siz yapmadıysanız bu e-postayı silin; şifreniz değişmez.',
        ], 'reset');
    }
}
