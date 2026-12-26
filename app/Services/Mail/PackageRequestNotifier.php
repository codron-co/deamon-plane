<?php

namespace App\Services\Mail;

use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SitePackageRequest;
use App\Services\SitePackages\Money;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Tells the operators that a site asked for a package or sent its receipt. Plane only:
 * the customer gets no mail, and the mail carries neither the receipt nor the contact.
 *
 * A site cannot flood the inbox: so many mails per site and day, and a receipt that is
 * replaced again within the hour is told once (the link always shows the last one).
 */
final class PackageRequestNotifier
{
    private const PER_SITE_PER_DAY = 5;

    public function __construct(private readonly PlatformOpsMailer $mailer) {}

    public function created(Site $site, SitePackageRequest $request): void
    {
        $this->send($site, $request, PlatformNotificationCatalog::PACKAGE_REQUEST_NEW, 'Yeni paket talebi '.$request->reference, 'yeni bir paket talebi gönderdi.');
    }

    public function receiptArrived(Site $site, SitePackageRequest $request): void
    {
        $this->send($site, $request, PlatformNotificationCatalog::PACKAGE_REQUEST_RECEIPT, 'Dekont geldi '.$request->reference, 'paket talebinin dekontunu gönderdi.', once: 'package-receipt-mail:'.$request->id);
    }

    private function send(Site $site, SitePackageRequest $request, string $key, string $subject, string $what, ?string $once = null): void
    {
        $budget = 'package-request-mail:'.$key.':'.$site->id;

        try {
            if (RateLimiter::tooManyAttempts($budget, self::PER_SITE_PER_DAY) || ($once !== null && RateLimiter::tooManyAttempts($once, 1))) {
                return;
            }
            if ($this->mailer->send($site, $key, $subject, $this->body($site, $request, $what))) {
                RateLimiter::hit($budget, 86400);
                $once !== null && RateLimiter::hit($once, 3600);
            }
        } catch (Throwable $exception) {
            // The request is stored; a mail problem must not turn it into an error for the customer.
            report($exception);
        }
    }

    private function body(Site $site, SitePackageRequest $request, string $what): string
    {
        $wanted = array_filter([
            $request->package_name,
            ...array_map(static fn (array $row): string => $row['name'].' +'.$row['quantity'], $request->addons),
        ]);

        $setup = array_map(
            static fn (array $row): string => 'Kurulum (tek seferlik): '.$row['name'].', '.Money::short($row['setup']['price'], $row['currency']).($row['setup']['from'] ? '’den başlar' : ''),
            array_values(array_filter($request->addons, static fn (array $row): bool => isset($row['setup']))),
        );

        return implode("\n", [
            $site->name.' '.$what,
            '',
            'Referans: '.$request->reference,
            'İstenen: '.implode(', ', $wanted),
            'Dönem: '.($request->period === SiteAgreement::PERIOD_YEARLY ? 'Yıllık' : 'Aylık'),
            'Liste tutarı: '.(Money::format($request->total, $request->currency) ?? 'fiyat girilmemiş'),
            ...$setup,
            '',
            'Siz onaylamadan sitenin paketi değişmez.',
            'Plane: '.route('ops.site-package-requests.show', $request),
        ]);
    }
}
