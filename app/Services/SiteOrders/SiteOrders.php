<?php

namespace App\Services\SiteOrders;

use App\Jobs\LaunchSiteJob;
use App\Jobs\SyncSiteOrderAccessJob;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayment;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Models\User;
use App\Services\SitePackages\SiteAgreementManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Takes orders and payments (docs/modules/site-orders.md). Building is SiteLauncher, stopping is SiteOrderAccess. */
final class SiteOrders
{
    /** Orders opened in the panel; an order of the shop may not start with it. */
    public const MANUAL_PREFIX = 'ELLE-';

    public function __construct(private readonly SiteAgreementManager $agreements) {}

    /**
     * A paid order of the shop. The same order twice returns the first one.
     *
     * @param  array<string, mixed>  $data  validated webhook body
     * @return array{order: SiteOrder, duplicate: bool}
     */
    public function place(array $data, ?string $ip): array
    {
        $settings = $this->settings();
        $print = self::fingerprint($data);
        if (($known = $this->known($data['order_no'], $print)) instanceof SiteOrder) {
            return ['order' => $known, 'duplicate' => true];
        }
        if (SiteOrderPayment::query()->where('payment_no', $data['payment_no'])->exists()) {
            throw SiteOrderRefused::because('payment_conflict', 409);
        }

        $package = SitePackage::findByRef($data['package']);
        if (! $package instanceof SitePackage || ! $settings->sells($package)) {
            throw SiteOrderRefused::because('package_unavailable');
        }
        $total = $this->verifiedTotal($package, $data['period'], $data['amount'], $data['currency'], $settings->vat_rate);

        try {
            $order = $this->create($settings, $package, [
                'order_no' => $data['order_no'],
                'source' => SiteOrder::SOURCE_WEBHOOK,
                'fingerprint' => $print,
                'customer_name' => $data['customer']['name'],
                'customer_email' => strtolower($data['customer']['email']),
                'customer_phone' => $data['customer']['phone'] ?? null,
                'period' => $data['period'],
                'total' => $total,
                'site_name' => $data['site']['name'],
                'custom_domain' => $data['site']['domain'] ?? null,
                ...self::meta($data['meta'] ?? null),
            ], (string) ($data['site']['subdomain'] ?? ''), $data['payment_no'], null, $ip);
        } catch (UniqueConstraintViolationException $exception) {
            // Two deliveries at once: the other one won.
            $known = $this->known($data['order_no'], $print);
            if ($known instanceof SiteOrder) {
                return ['order' => $known, 'duplicate' => true];
            }

            throw $exception;
        }

        return ['order' => $order, 'duplicate' => false];
    }

    /**
     * A site opened by a Super Admin without an order of the shop.
     *
     * @param  array<string, mixed>  $data
     */
    public function open(array $data, User $actor, ?string $ip): SiteOrder
    {
        $settings = $this->settings();
        $package = SitePackage::query()->where('is_active', true)->findOrFail($data['site_package_id']);

        return $this->create($settings, $package, [
            'order_no' => self::MANUAL_PREFIX.Str::upper(Str::random(8)),
            'source' => SiteOrder::SOURCE_MANUAL,
            'customer_name' => $data['customer_name'],
            'customer_email' => strtolower($data['customer_email']),
            'customer_phone' => $data['customer_phone'] ?? null,
            'period' => $data['period'],
            'total' => SiteOrderPrice::total($package, $data['period'], $settings->vat_rate),
            'site_name' => $data['site_name'],
            'custom_domain' => $data['custom_domain'] ?? null,
        ], (string) ($data['subdomain'] ?? ''), null, $actor, $ip);
    }

    /**
     * A renewal paid in the shop. The same payment twice changes nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array{order: SiteOrder, duplicate: bool}
     */
    public function renew(array $data, ?string $ip): array
    {
        $settings = $this->settings();
        $order = SiteOrder::query()->where('order_no', $data['order_no'])->first()
            ?? throw SiteOrderRefused::because('order_not_found', 404);

        $known = SiteOrderPayment::query()->where('payment_no', $data['payment_no'])->first();
        if ($known instanceof SiteOrderPayment) {
            return $this->knownRenewal($order, $known);
        }

        $package = $this->renewalPackage($order);
        $total = $this->verifiedTotal($package, $data['period'], $data['amount'], $data['currency'], $settings->vat_rate);

        try {
            return ['order' => $this->extend($order, $package, $data['period'], $data['payment_no'], $total, SiteOrder::SOURCE_WEBHOOK, null, $ip), 'duplicate' => false];
        } catch (UniqueConstraintViolationException $exception) {
            $known = SiteOrderPayment::query()->where('payment_no', $data['payment_no'])->first();
            if ($known instanceof SiteOrderPayment) {
                return $this->knownRenewal($order, $known);
            }

            throw $exception;
        }
    }

    /** A payment that came another way (bank transfer), entered by a Super Admin. */
    public function recordPayment(SiteOrder $order, string $period, string $paymentNo, User $actor, ?string $ip): SiteOrder
    {
        $settings = $this->settings();
        $package = $this->renewalPackage($order);

        try {
            return $this->extend($order, $package, $period, $paymentNo, SiteOrderPrice::total($package, $period, $settings->vat_rate), SiteOrder::SOURCE_MANUAL, $actor, $ip);
        } catch (UniqueConstraintViolationException) {
            throw SiteOrderRefused::because('payment_conflict', 409);
        }
    }

    /** What an order asked for; the package decides the modules and the settings the theme. Never refuses an order. */
    private static function meta(mixed $meta): array
    {
        $meta = is_array($meta) ? $meta : [];
        $theme = is_string($meta['theme'] ?? null) ? trim($meta['theme']) : '';
        $modules = [];
        foreach (is_array($meta['modules'] ?? null) ? $meta['modules'] : [] as $module) {
            if (is_string($module) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', trim($module)) === 1) {
                $modules[] = trim($module);
            }
        }

        return [
            'requested_theme' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/', $theme) === 1 ? $theme : null,
            'requested_modules' => $modules === [] ? null : array_slice(array_values(array_unique($modules)), 0, 50),
        ];
    }

    private function settings(): SiteOrderSetting
    {
        $settings = SiteOrderSetting::current();
        if (! $settings->enabled) {
            throw SiteOrderRefused::because('closed', 503);
        }

        return $settings;
    }

    private function known(string $orderNo, string $print): ?SiteOrder
    {
        $order = SiteOrder::query()->where('order_no', $orderNo)->first();
        if ($order instanceof SiteOrder && ! hash_equals((string) $order->fingerprint, $print)) {
            throw SiteOrderRefused::because('order_conflict', 409);
        }

        return $order;
    }

    /** @return array{order: SiteOrder, duplicate: bool} */
    private function knownRenewal(SiteOrder $order, SiteOrderPayment $payment): array
    {
        if ($payment->site_order_id !== $order->id || $payment->kind !== SiteOrderPayment::KIND_RENEWAL) {
            throw SiteOrderRefused::because('payment_conflict', 409);
        }

        return ['order' => $order->fresh() ?? $order, 'duplicate' => true];
    }

    private function verifiedTotal(SitePackage $package, string $period, string $paid, string $currency, int $vatRate): string
    {
        $total = SiteOrderPrice::total($package, $period, $vatRate) ?? throw SiteOrderRefused::because('price_missing');
        if (! SiteOrderPrice::matches($total, $package->currency, $paid, $currency)) {
            throw SiteOrderRefused::because('amount_mismatch');
        }

        return $total;
    }

    /** The package the site has today: an approved upgrade is renewed at its own price. */
    private function renewalPackage(SiteOrder $order): SitePackage
    {
        return $order->site?->agreement?->package ?? $order->package ?? throw SiteOrderRefused::because('package_unavailable');
    }

    /** @param  array<string, mixed>  $values */
    private function create(SiteOrderSetting $settings, SitePackage $package, array $values, string $label, ?string $paymentNo, ?User $actor, ?string $ip): SiteOrder
    {
        $start = now();
        $end = self::periodEnd($start, $values['period']);
        $label = SiteOrderAddress::allocate($label, $values['site_name'], $settings->domain());

        $order = DB::transaction(function () use ($settings, $package, $values, $label, $paymentNo, $actor, $ip, $start, $end): SiteOrder {
            $order = SiteOrder::query()->create([
                ...$values,
                'site_package_id' => $package->id,
                'amount' => $package->priceFor($values['period']),
                'vat_rate' => $settings->vat_rate,
                'currency' => $package->currency,
                'label' => $label,
                'host' => $label.'.'.$settings->domain(),
                'status' => SiteOrder::LAUNCHING,
                'period_start' => $start,
                'period_end' => $end,
                'created_by' => $actor?->id,
            ]);
            if ($paymentNo !== null) {
                $this->payment($order, $paymentNo, SiteOrderPayment::KIND_NEW, $values['source'], $values['period'], $values['total'], $start, $end, $actor);
            }
            $order->audit($actor === null ? 'site_order.received' : 'site_order.opened', ['package' => $package->slug, 'period' => $values['period'], 'total' => $values['total']], $actor, $ip);

            return $order;
        });

        LaunchSiteJob::dispatch((string) $order->id)->afterCommit();

        return $order;
    }

    private function extend(SiteOrder $order, SitePackage $package, string $period, string $paymentNo, ?string $total, string $source, ?User $actor, ?string $ip): SiteOrder
    {
        $order = DB::transaction(function () use ($order, $package, $period, $paymentNo, $total, $source, $actor, $ip): SiteOrder {
            /** @var SiteOrder $order */
            $order = SiteOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status === SiteOrder::CLOSED || ($order->stepDone('create_site') && ($order->site === null || $order->site->trashed()))) {
                throw SiteOrderRefused::because('order_closed', 409);
            }

            // A suspended site was closed in between, so its new period starts today.
            $start = $order->status === SiteOrder::SUSPENDED || $order->period_end === null ? now() : $order->period_end;
            $end = self::periodEnd($start, $period);
            $this->payment($order, $paymentNo, SiteOrderPayment::KIND_RENEWAL, $source, $period, $total, $start, $end, $actor);

            $order->fill([
                'site_package_id' => $package->id,
                'period' => $period,
                'amount' => $package->priceFor($period),
                'total' => $total,
                'period_start' => $start,
                'period_end' => $end,
                'grace_ends_at' => null,
                'suspended_at' => null,
                'deletion_pending_at' => null,
                'status' => in_array($order->status, [SiteOrder::GRACE, SiteOrder::SUSPENDED], true) ? SiteOrder::ACTIVE : $order->status,
            ])->save();
            $order->audit('site_order.renewed', ['payment' => $paymentNo, 'period_end' => $end->toDateString()], $actor, $ip);

            if ($order->site?->agreement?->package instanceof SitePackage) {
                $this->agreements->save($order->site, $order->site->agreement->package, ['period' => $period, 'ends_at' => $end->toDateString()], $actor, $ip);
            }

            return $order;
        });

        SyncSiteOrderAccessJob::dispatch((string) $order->id)->afterCommit();

        return $order;
    }

    private function payment(SiteOrder $order, string $no, string $kind, string $source, string $period, ?string $total, Carbon $start, Carbon $end, ?User $actor): void
    {
        $order->payments()->create([
            'payment_no' => $no,
            'kind' => $kind,
            'source' => $source,
            'period' => $period,
            'total' => $total,
            'currency' => $order->currency,
            'period_start' => $start,
            'period_end' => $end,
            'created_by' => $actor?->id,
        ]);
    }

    public static function periodEnd(Carbon $start, string $period): Carbon
    {
        return $period === SiteAgreement::PERIOD_YEARLY ? $start->copy()->addYearNoOverflow() : $start->copy()->addMonthNoOverflow();
    }

    /** @param  array<string, mixed>  $data */
    private static function fingerprint(array $data): string
    {
        return hash('sha256', (string) json_encode([
            $data['payment_no'], strtolower($data['package']), $data['period'], $data['amount'], strtoupper($data['currency']), strtolower($data['customer']['email']),
        ]));
    }
}
