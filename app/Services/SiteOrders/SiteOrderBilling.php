<?php

namespace App\Services\SiteOrders;

use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Services\SitePackages\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily look at the periods: reminder, 7 days of grace, suspension, and after 30 days only
 * the mark "waiting for deletion". Nothing here deletes data.
 */
final class SiteOrderBilling
{
    public const REMINDER_DAYS = 7;

    public const LAST_REMINDER_DAYS = 1;

    public const GRACE_DAYS = 7;

    public const KEEP_DAYS = 30;

    /** A pass this late after the end starts the grace today, so nobody is closed without notice. */
    private const LATE_HOURS = 36;

    public function __construct(
        private readonly SiteOrderAccess $access,
        private readonly SiteOrderMailer $mailer,
    ) {}

    public function run(): void
    {
        if (! SiteOrderSetting::isOn()) {
            return;
        }

        SiteOrder::query()
            ->whereIn('status', [SiteOrder::ACTIVE, SiteOrder::GRACE, SiteOrder::SUSPENDED])
            ->whereNotNull('period_end')
            ->where('period_end', '<=', now()->addDays(self::REMINDER_DAYS))
            ->chunkById(100, function ($orders): void {
                foreach ($orders as $order) {
                    try {
                        $this->check((string) $order->id);
                    } catch (Throwable $exception) {
                        // One order must not stop the others.
                        report($exception);
                    }
                }
            });
    }

    public function check(string $orderId): void
    {
        $order = SiteOrder::query()->findOrFail($orderId);
        if ($order->site === null) {
            $order->close();

            return;
        }
        // Archived by an operator: no mail and no change until it is restored or deleted.
        if ($order->site->trashed()) {
            return;
        }

        [$order, $marked] = DB::transaction(function () use ($orderId): array {
            /** @var SiteOrder $order */
            $order = SiteOrder::query()->lockForUpdate()->findOrFail($orderId);

            return [$order, $this->move($order)];
        });

        if ($order->status === SiteOrder::SUSPENDED) {
            $this->access->sync($orderId);
        }
        if ($marked) {
            $this->mailer->alert($order, 'Veri silinmeyi bekliyor: '.$order->order_no, implode("\n", [
                'Bu sitenin ödemesi '.self::KEEP_DAYS.' gündür yok, site kapalı.',
                'Hiçbir şey silinmedi ve kendiliğinden silinmez; silme kararını siz verirsiniz.',
            ]));
        }

        $this->notify($order);
    }

    /** @return bool the order was marked as waiting for deletion now */
    private function move(SiteOrder $order): bool
    {
        $now = now();
        $end = $order->period_end;
        if ($end === null || $now->lt($end)) {
            return false;
        }

        if ($order->status === SiteOrder::ACTIVE) {
            $from = $now->gt($end->copy()->addHours(self::LATE_HOURS)) ? $now : $end;
            $order->fill(['status' => SiteOrder::GRACE, 'grace_ends_at' => $from->copy()->addDays(self::GRACE_DAYS)])->save();
            $order->audit('site_order.grace_started', ['grace_ends_at' => $order->grace_ends_at?->toDateString()]);

            return false;
        }

        if ($order->status === SiteOrder::GRACE && $order->grace_ends_at !== null && $now->gte($order->grace_ends_at)) {
            $order->fill(['status' => SiteOrder::SUSPENDED, 'suspended_at' => $now, 'access_tried_at' => null, 'access_error' => null])->save();
            $order->audit('site_order.suspended');

            return false;
        }

        if ($order->status === SiteOrder::SUSPENDED && $order->deletion_pending_at === null
            && $order->suspended_at !== null && $now->gte($order->suspended_at->copy()->addDays(self::KEEP_DAYS))) {
            $order->fill(['deletion_pending_at' => $now])->save();
            $order->audit('site_order.deletion_pending');

            return true;
        }

        return false;
    }

    /** One mail per kind and period; a mail that could not be sent is tried again the next day. */
    private function notify(SiteOrder $order): void
    {
        $kind = match ($order->status) {
            SiteOrder::GRACE => SiteOrderMailer::GRACE,
            SiteOrder::SUSPENDED => SiteOrderMailer::SUSPENDED,
            SiteOrder::ACTIVE => match (true) {
                now()->gte($order->period_end->copy()->subDays(self::LAST_REMINDER_DAYS)) => SiteOrderMailer::REMINDER_LAST,
                now()->gte($order->period_end->copy()->subDays(self::REMINDER_DAYS)) => SiteOrderMailer::REMINDER,
                default => null,
            },
            default => null,
        };
        $period = (string) $order->period_end?->toDateString();
        if ($kind === null || ($order->notified[$kind] ?? null) === $period) {
            return;
        }

        try {
            if (! $this->mailer->isReady()) {
                throw StepFailed::because('mail_not_ready');
            }
            $this->mailer->send($order, $kind);
            $order->fill(['notified' => [...($order->notified ?? []), $kind => $period], 'mail_error' => null])->save();
        } catch (Throwable $exception) {
            $reason = $this->mailer->reason($exception);
            Log::warning('site_order.mail_failed', ['order' => $order->order_no, 'kind' => $kind, 'error' => $reason]);
            $order->fill(['mail_error' => $reason])->save();
        }
    }

    /** What the next period costs, VAT included; null when there is no list price. */
    public static function renewalPrice(SiteOrder $order): ?string
    {
        $package = $order->site?->agreement?->package ?? $order->package;
        $total = $package instanceof SitePackage ? SiteOrderPrice::total($package, $order->period, SiteOrderSetting::current()->vat_rate) : null;

        return $total === null ? null : Money::short($total, $package->currency === 'TRY' ? 'TL' : $package->currency);
    }
}
