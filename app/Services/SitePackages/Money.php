<?php

namespace App\Services\SitePackages;

/**
 * Decimal strings to kuruş (minor units) and back, so totals never go through floats.
 */
final class Money
{
    /** Highest price, special price or fixed discount a form or tool may set; fits decimal(12,2). */
    public const MAX_AMOUNT = 9_999_999.99;

    /** Highest total that is still worked out, in kuruş. Far from the integer limit, also after × 10000 for a percentage. */
    public const MAX_TOTAL_MINOR = 100_000_000_000_000;

    public static function toMinor(string|int|null $amount): ?int
    {
        $amount = trim((string) $amount);
        if (preg_match('/\A(\d{1,12})(?:\.(\d{1,2}))?\z/', $amount, $parts) !== 1) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function toDecimal(?int $minor): ?string
    {
        return $minor === null ? null : intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** 1.234,50 TRY */
    public static function format(string|int|null $amount, string $currency): ?string
    {
        $minor = self::toMinor($amount);

        return $minor === null
            ? null
            : number_format(intdiv($minor, 100), 0, ',', '.').','.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT).' '.$currency;
    }

    /** Setup fee of the catalog: 15.000 TRY, or 350.000 TRY’den başlar. */
    public static function setup(string|int|null $amount, bool $from, string $currency): ?string
    {
        $text = self::short($amount, $currency);

        return $text !== null && $from ? (string) __('site_packages.price_from', ['price' => $text]) : $text;
    }

    /** 1.234 TRY, and 1.234,50 TRY when there are kuruş. Without a currency the number alone. */
    public static function short(string|int|null $amount, string $currency = ''): ?string
    {
        $text = self::format($amount, $currency);

        return $text === null ? null : trim(str_replace(',00 ', ' ', $text));
    }
}
