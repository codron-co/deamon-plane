<?php

namespace App\Jobs;

use App\Services\MailCustomers\MailManagerMailer;
use App\Services\MailCustomers\MailManagers;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Invitation mail for a customer's manager. Encrypted in the queue: it carries the link.
 */
class SendMailManagerInviteJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        private readonly string $email,
        private readonly ?string $name,
        private readonly string $customer,
        #[\SensitiveParameter] private readonly string $url,
    ) {}

    public function handle(MailManagerMailer $mailer, MailManagers $managers): void
    {
        if (! $mailer->ready()) {
            return;
        }

        $mailer->send($this->email, [
            'title' => 'E-posta yönetimi daveti: '.$this->customer,
            'name' => $this->name,
            'text' => $this->customer.' e-posta hesaplarını yönetmeniz için size erişim verildi. Kutu açabilir, şifre bağlantısı gönderebilir ve yönlendirmeleri düzenleyebilirsiniz.'
                .($managers->usesMailbox($this->email) ? ' Girişte bu adresin e-posta şifresini kullanırsınız.' : ''),
            'button' => 'Daveti kabul et',
            'url' => $this->url,
            'note' => 'Bağlantı '.MailManagers::INVITE_DAYS.' gün geçerlidir ve bir kez kullanılır. Bu daveti beklemiyorsanız bir şey yapmanız gerekmez.',
        ], 'invite');
    }
}
