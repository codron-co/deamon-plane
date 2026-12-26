<?php

namespace App\Services\SiteOrders;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Services\Coolify\CoolifyApiException;
use App\Services\Sites\SiteLifecycle;
use App\Services\Sites\SiteLifecycleException;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Brings the site in line with the order: suspended = stopped, paid = running again.
 *
 * Only a site this order stopped is started, so a payment never opens what an operator closed;
 * and a site an operator opened again by hand is not stopped a second time.
 */
final class SiteOrderAccess
{
    /** Minutes before a failed stop or start is tried again. */
    public const RETRY_MINUTES = 10;

    public function __construct(
        private readonly SiteLifecycle $lifecycle,
        private readonly SiteOrderMailer $mailer,
    ) {}

    /** @return Builder<SiteOrder> orders whose site does not match them yet */
    public static function pending(): Builder
    {
        return SiteOrder::query()
            ->whereNotNull('site_id')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $stop) => $stop->where('status', SiteOrder::SUSPENDED)->where('stopped_site', false))
                ->orWhere(fn (Builder $start) => $start->whereIn('status', [SiteOrder::ACTIVE, SiteOrder::GRACE])->where('stopped_site', true)))
            ->where(fn (Builder $query) => $query->whereNull('access_tried_at')->orWhere('access_tried_at', '<=', now()->subMinutes(self::RETRY_MINUTES)));
    }

    public function sync(string $orderId): void
    {
        $lock = SiteLauncher::lock($orderId);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->run($orderId);
        } finally {
            $lock->release();
        }
    }

    private function run(string $orderId): void
    {
        $order = SiteOrder::query()->find($orderId);
        if (! SiteOrderSetting::isOn() || ! $order instanceof SiteOrder) {
            return;
        }

        $site = $order->site;
        $stop = $order->status === SiteOrder::SUSPENDED && ! $order->stopped_site;
        $start = in_array($order->status, [SiteOrder::ACTIVE, SiteOrder::GRACE], true) && $order->stopped_site;
        if (! $site instanceof Site || $site->trashed() || (! $stop && ! $start)) {
            return;
        }

        try {
            if ($stop && $site->status !== SiteStatus::Stopped) {
                $this->lifecycle->deactivate($site, null, null);
                $order->stopped_site = true;
            } elseif ($start) {
                if ($site->status === SiteStatus::Stopped) {
                    $this->lifecycle->activate($site, null, null);
                }
                $order->stopped_site = false;
            }
            $order->fill(['access_error' => null, 'access_tried_at' => $order->isDirty('stopped_site') ? null : now()])->save();
        } catch (Throwable $exception) {
            $known = $exception instanceof SiteLifecycleException || $exception instanceof CoolifyApiException;
            if (! $known) {
                report($exception);
            }
            $message = $known ? $exception->getMessage() : StepFailed::text('unexpected');
            $first = $order->access_error === null;
            $order->fill(['access_error' => mb_substr($message, 0, 1000), 'access_tried_at' => now()])->save();
            if ($first) {
                $order->audit('site_order.access_failed', ['error' => mb_substr($message, 0, 500)]);
                $this->mailer->alert($order, ($stop ? 'Site durdurulamadı: ' : 'Site açılamadı: ').$order->order_no, 'Hata: '.$message."\n".'Plane '.self::RETRY_MINUTES.' dakikada bir yeniden dener.');
            }
        }
    }
}
