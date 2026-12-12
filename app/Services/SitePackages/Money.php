<?php

namespace App\Services\SitePackages;

/**
 * Decimal strings to kuruş (minor units) and back, so totals never go through floats.
 */
final class Money
{
    public static function toMinor(string|int|null $amount): ?int
    {
        $amount = trim((string) $amount);
        if (preg_match('/\A(\d+)(?:\.(\d{1,2}))?\z/', $amount, $parts) !== 1) {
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
}
