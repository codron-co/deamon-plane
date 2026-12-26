<?php

namespace App\Services\SitePackages;

use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;

/**
 * Total of an agreement for its period: list prices, special prices, discount.
 *
 * A missing price is never counted as zero: the total stays null and `missing`
 * names what has no price. Prices in different currencies are not added up, and an
 * amount above Money::MAX_TOTAL_MINOR is reported as `too_large`, not worked out.
 *
 * One-time setup fees are apart in `setup` and never part of the period's total or discount.
 */
final class SiteAgreementPricing
{
    /**
     * @return array{
     *     period: string, currency: string|null, complete: bool, currency_mismatch: bool, too_large: bool, missing: list<string>,
     *     lines: list<array{kind: string, slug: string, name: string, quantity: int, currency: string, list_price: string|null, unit_price: string|null, custom: bool, total: string|null}>,
     *     list_total: string|null, subtotal: string|null, discount: string|null, total: string|null,
     *     setup: array{
     *         currency: string|null, total: string|null, missing: list<string>,
     *         lines: list<array{slug: string, name: string, currency: string, list_price: string|null, from: bool, price: string|null, custom: bool}>
     *     }|null
     * }|null null = no package on the agreement
     */
    public static function for(SiteAgreement $agreement): ?array
    {
        $agreement->loadMissing(['package', 'addons.addon']);
        $package = $agreement->package;
        if (! $package instanceof SitePackage) {
            return null;
        }

        $lines = [self::line('package', $package->slug, $package->name, 1, $package->currency, $package->priceFor($agreement->period), $agreement->package_price)];
        foreach ($agreement->addons as $row) {
            if ($row->addon !== null) {
                $lines[] = self::line('addon', $row->addon->slug, $row->addon->name, max(1, $row->quantity), $row->addon->currency, $row->addon->priceFor($agreement->period), $row->unit_price);
            }
        }

        $currencies = array_values(array_unique(array_column($lines, 'currency')));
        $mismatch = count($currencies) > 1;
        $missing = array_values(array_map(
            static fn (array $line): string => $line['name'],
            array_filter($lines, static fn (array $line): bool => $line['unit_price'] === null),
        ));

        $listTotal = $mismatch ? null : self::sum($lines, 'list_price');
        $subtotal = $mismatch ? null : self::sum($lines, 'unit_price');
        $discount = $subtotal === null ? null : self::discount($agreement, $subtotal);

        return [
            'period' => $agreement->period,
            'currency' => $mismatch ? null : $currencies[0],
            'complete' => $subtotal !== null,
            'currency_mismatch' => $mismatch,
            'too_large' => ! $mismatch && $missing === [] && $subtotal === null,
            'missing' => $missing,
            'lines' => $lines,
            'list_total' => Money::toDecimal($listTotal),
            'subtotal' => Money::toDecimal($subtotal),
            'discount' => Money::toDecimal($discount),
            'total' => $subtotal === null ? null : Money::toDecimal($subtotal - (int) $discount),
            'setup' => self::setup($agreement),
        ];
    }

    /**
     * One-time setup fees, once per add-on whatever its quantity. A "from" price is not an
     * amount: until one is agreed the line has no price and `missing` names it. The discount
     * of the agreement is on the period, not on these.
     *
     * @return array{
     *     currency: string|null, total: string|null, missing: list<string>,
     *     lines: list<array{slug: string, name: string, currency: string, list_price: string|null, from: bool, price: string|null, custom: bool}>
     * }|null null = no add-on has a setup fee
     */
    private static function setup(SiteAgreement $agreement): ?array
    {
        $lines = [];
        $sum = 0;
        foreach ($agreement->addons as $row) {
            $addon = $row->addon;
            if ($addon === null || ($addon->price_setup === null && $row->setup_price === null)) {
                continue;
            }
            $price = $row->setup_price ?? $addon->setupListPrice();
            $minor = Money::toMinor($price);
            $sum = $sum === null || $minor === null ? null : self::capped($sum + $minor);
            $lines[] = [
                'slug' => $addon->slug,
                'name' => $addon->name,
                'currency' => $addon->currency,
                'list_price' => $addon->price_setup,
                'from' => $addon->price_setup_from,
                'price' => $price,
                'custom' => $row->setup_price !== null,
            ];
        }
        if ($lines === []) {
            return null;
        }

        $currencies = array_values(array_unique(array_column($lines, 'currency')));

        return [
            'currency' => count($currencies) === 1 ? $currencies[0] : null,
            'total' => count($currencies) === 1 ? Money::toDecimal($sum) : null,
            'missing' => array_values(array_column(array_filter($lines, static fn (array $line): bool => $line['price'] === null), 'name')),
            'lines' => $lines,
        ];
    }

    /**
     * List price of what a site asks for, with or without a package: same lines and the
     * same rule, a missing price or mixed currencies give a null total.
     *
     * @param  list<array{addon: SiteAddon, quantity: int}>  $addons
     * @return array{currency: string|null, total: string|null, package_price: string|null}
     */
    public static function quote(?SitePackage $package, array $addons, string $period): array
    {
        $lines = $package === null ? [] : [self::line('package', $package->slug, $package->name, 1, $package->currency, $package->priceFor($period), null)];
        foreach ($addons as ['addon' => $addon, 'quantity' => $quantity]) {
            $lines[] = self::line('addon', $addon->slug, $addon->name, $quantity, $addon->currency, $addon->priceFor($period), null);
        }

        $currencies = array_values(array_unique(array_column($lines, 'currency')));

        return [
            'currency' => count($currencies) === 1 ? $currencies[0] : null,
            'total' => count($currencies) === 1 ? Money::toDecimal(self::sum($lines, 'list_price')) : null,
            'package_price' => $package?->priceFor($period),
        ];
    }

    /**
     * @return array{kind: string, slug: string, name: string, quantity: int, currency: string, list_price: string|null, unit_price: string|null, custom: bool, total: string|null}
     */
    private static function line(string $kind, string $slug, string $name, int $quantity, string $currency, ?string $list, ?string $custom): array
    {
        $unit = $custom ?? $list;
        $minor = Money::toMinor($unit);

        return [
            'kind' => $kind,
            'slug' => $slug,
            'name' => $name,
            'quantity' => $quantity,
            'currency' => $currency,
            'list_price' => $list,
            'unit_price' => $unit,
            'custom' => $custom !== null,
            'total' => $minor === null ? null : Money::toDecimal(self::capped($minor * $quantity)),
        ];
    }

    /**
     * @param  list<array{quantity: int, list_price: string|null, unit_price: string|null}>  $lines
     * @param  'list_price'|'unit_price'  $field
     */
    private static function sum(array $lines, string $field): ?int
    {
        $sum = 0;
        foreach ($lines as $line) {
            $minor = Money::toMinor($line[$field]);
            if ($minor === null) {
                return null;
            }
            $sum = self::capped($sum + $minor * $line['quantity']);
            if ($sum === null) {
                return null;
            }
        }

        return $sum;
    }

    /** null = too large to work with (PHP turns an integer overflow into a float). */
    private static function capped(int|float $minor): ?int
    {
        return is_int($minor) && $minor <= Money::MAX_TOTAL_MINOR ? $minor : null;
    }

    /** Kuruş off the subtotal: percent rounded half up, never more than the subtotal. */
    private static function discount(SiteAgreement $agreement, int $subtotal): int
    {
        $value = Money::toMinor($agreement->discount_value) ?? 0;

        return min($subtotal, match ($agreement->discount_type) {
            // 12.50 % is 1250 here, so the divisor is 100 × 100.
            SiteAgreement::DISCOUNT_PERCENT => intdiv($subtotal * $value + 5000, 10000),
            SiteAgreement::DISCOUNT_FIXED => $value,
            default => 0,
        });
    }
}
