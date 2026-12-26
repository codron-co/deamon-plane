<?php

namespace App\Services\SiteOrders;

use App\Models\SitePackage;
use App\Services\SitePackages\Money;

/** What a package costs, from Plane's own record. The price in a request is only compared with it. */
final class SiteOrderPrice
{
    /** List price plus VAT, in kuruş rounding half up; null when the package has no price for the period. */
    public static function total(SitePackage $package, string $period, int $vatRate): ?string
    {
        $net = Money::toMinor($package->priceFor($period));

        return $net === null || $net <= 0 ? null : Money::toDecimal(intdiv($net * (100 + $vatRate) + 50, 100));
    }

    public static function matches(string $total, string $currency, string $paid, string $paidCurrency): bool
    {
        return Money::toMinor($total) === Money::toMinor($paid) && strtoupper($currency) === strtoupper($paidCurrency);
    }
}
