<?php

namespace App\Services\SiteOrders;

use App\Mail\SiteOrderMail;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Services\Mail\PlatformNotificationCatalog;
use App\Services\Mail\PlatformOpsMailer;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Mails of the self-service sites: to the customer over Plane's own SMTP, and alerts to the operators. */
final class SiteOrderMailer
{
    public const WELCOME = 'welcome';

    public const REMINDER = 'reminder';

    public const REMINDER_LAST = 'reminder_last';

    public const GRACE = 'grace';

    public const SUSPENDED = 'suspended';

    public const BRAND = 'SiteHemen Oluşturucu';

    public const DEFAULT_ACCOUNT_URL = 'https://sitehemen.com';

    public function __construct(private readonly PlatformOpsMailer $mailer) {}

    public function isReady(): bool
    {
        return PlatformMailSetting::current()->isReady();
    }

    /** @throws Throwable */
    public function send(SiteOrder $order, string $kind): void
    {
        $settings = PlatformMailSetting::current();
        $this->mailer->useRuntimeMailer($settings);

        Mail::mailer('platform_ops')->to($order->customer_email)->send(new SiteOrderMail(
            self::content($order, $kind),
            (string) $settings->from_address,
            SiteOrderSetting::current()->support_email,
        ));
    }

    public function reason(Throwable $exception): string
    {
        return mb_substr($this->mailer->redact($exception), 0, 300);
    }

    /** To the operators only. Needs a site, because Plane's alerts belong to one; without it the panel shows the error. */
    public function alert(SiteOrder $order, string $subject, string $body): void
    {
        $site = $order->site;
        if (! $site instanceof Site) {
            return;
        }

        try {
            $this->mailer->send(
                $site,
                PlatformNotificationCatalog::SITE_ORDER_ATTENTION,
                $subject,
                $body."\n\n".'Sipariş: '.route('ops.site-orders.show', $order),
                operatorsOnly: true,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return array{title: string, name: string, paragraphs: list<string>, button: string|null, url: string|null, note: string|null} */
    public static function content(SiteOrder $order, string $kind): array
    {
        $end = (string) $order->period_end?->timezone(config('app.timezone'))->format('d.m.Y');
        $grace = (string) $order->grace_ends_at?->timezone(config('app.timezone'))->format('d.m.Y');
        $price = SiteOrderBilling::renewalPrice($order);
        $cost = $price === null ? '' : ' Yeni dönemin ücreti KDV dahil '.$price.'.';
        $account = SiteOrderSetting::current()->account_url ?: self::DEFAULT_ACCOUNT_URL;

        $mail = match ($kind) {
            self::WELCOME => [
                'title' => 'Siteniz hazır',
                'paragraphs' => [
                    $order->site_name.' için siteniz kuruldu. Adresi: '.$order->host,
                    'Yönetim panelinize girmek için size ayrı bir e-posta gönderdik. O e-postadaki bağlantıdan şifrenizi belirleyin.',
                    'Siteniz şimdilik taslak durumda ve ziyaretçilere kapalı. Metinlerinizi ve görsellerinizi ekledikten sonra panelden yayına alabilirsiniz.',
                ],
                'button' => 'Yönetim paneline git',
                'url' => $order->url().'/admin',
                'note' => 'İlk döneminiz '.$end.' tarihinde bitiyor. Bitmeden önce size haber vereceğiz.',
            ],
            self::REMINDER, self::REMINDER_LAST => [
                'title' => $kind === self::REMINDER_LAST ? 'Döneminiz bitmek üzere' : 'Döneminiz yakında bitiyor',
                'paragraphs' => [
                    $order->host.' adresindeki sitenizin dönemi '.$end.' tarihinde bitiyor.'.$cost,
                    'Sitenizin açık kalması için bu tarihe kadar yenileyebilirsiniz.',
                ],
                'button' => 'Dönemi yenile',
                'url' => $account,
                'note' => 'Ödemenizi yaptıysanız bu e-postayı dikkate almayın.',
            ],
            self::GRACE => [
                'title' => 'Döneminiz bitti',
                'paragraphs' => [
                    $order->host.' adresindeki sitenizin dönemi '.$end.' tarihinde bitti.'.$cost,
                    'Siteniz şu an açık. '.$grace.' tarihine kadar ödeme gelmezse siteniz geçici olarak kapanacak.',
                ],
                'button' => 'Dönemi yenile',
                'url' => $account,
                'note' => 'Ödemenizi yaptıysanız bu e-postayı dikkate almayın.',
            ],
            default => [
                'title' => 'Siteniz geçici olarak kapatıldı',
                'paragraphs' => [
                    $order->host.' adresindeki siteniz, ödemesi gelmediği için kapatıldı.'.$cost,
                    'Verileriniz duruyor. Ödemeniz ulaştığında siteniz kaldığı yerden yeniden açılır.',
                    'Ödemesi gelmeyen sitelerin verilerini en az '.SiteOrderBilling::KEEP_DAYS.' gün saklarız.',
                ],
                'button' => 'Dönemi yenile',
                'url' => $account,
                'note' => null,
            ],
        };

        return ['name' => $order->customer_name] + $mail;
    }
}
