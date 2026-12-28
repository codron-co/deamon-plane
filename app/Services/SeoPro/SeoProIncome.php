<?php

namespace App\Services\SeoPro;

use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SiteAgreementAddon;
use App\Services\SitePackages\Money;
use App\Services\SitePackages\SiteAgreementPricing;

/**
 * What a site pays a month for SEO Pro and its extra credits, for the operator's profit view only
 * (docs/modules/seo-pro.md). Nothing of this is ever sent to a site.
 */
final class SeoProIncome
{
    private const CURRENCY = 'TRY';

    /**
     * Kuruş without VAT: the agreed unit price, else the list price, of every add-on that opens
     * SEO Pro or raises its limits, less the discount of the agreement; a yearly price counts with
     * a twelfth. null when there is none, one has no price, or it is not in TRY.
     */
    public static function monthly(Site $site): ?int
    {
        $agreement = $site->agreement;
        if (! $agreement instanceof SiteAgreement || ! $agreement->isAssigned()) {
            return null;
        }
        $agreement->loadMissing('addons.addon');

        $sum = null;
        foreach ($agreement->addons as $row) {
            $addon = $row->addon;
            if ($addon === null || ! self::belongs($addon)) {
                continue;
            }
            $price = self::price($row, $addon, $agreement->period);
            if ($price === null) {
                return null;
            }
            $sum += $price;
        }
        $sum = $sum === null ? null : self::discounted($agreement, $sum);

        return $sum !== null && $agreement->period === SiteAgreement::PERIOD_YEARLY ? (int) round($sum / 12) : $sum;
    }

    private static function belongs(SiteAddon $addon): bool
    {
        return in_array(SeoPro::MODULE, $addon->moduleSlugs(), true) || isset($addon->moduleLimits()[SeoPro::MODULE]);
    }

    private static function price(SiteAgreementAddon $row, SiteAddon $addon, string $period): ?int
    {
        $minor = $addon->currency === self::CURRENCY ? Money::toMinor($row->unit_price ?? $addon->priceFor($period)) : null;

        return $minor === null ? null : $minor * max(1, $row->quantity);
    }

    /** The share of these add-ons in the discount; null when a fixed one cannot be shared out. */
    private static function discounted(SiteAgreement $agreement, int $sum): ?int
    {
        if ($agreement->discount_type === SiteAgreement::DISCOUNT_PERCENT) {
            return $sum - (int) round($sum * (float) $agreement->discount_value / 100);
        }
        if ($agreement->discount_type !== SiteAgreement::DISCOUNT_FIXED) {
            return $sum;
        }

        $pricing = SiteAgreementPricing::for($agreement);
        $subtotal = Money::toMinor($pricing['subtotal'] ?? null);

        return $subtotal === null ? null : $sum - ($subtotal > 0 ? (int) round(Money::toMinor($pricing['discount'] ?? null) * ($sum / $subtotal)) : 0);
    }
}
