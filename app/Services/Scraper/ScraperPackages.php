<?php

namespace App\Services\Scraper;

/**
 * Package catalog from config/scraper.php (prices are display / invoicing only).
 */
final class ScraperPackages
{
    public const FREE = 'free';

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys((array) config('scraper.packages', []));
    }

    public static function exists(string $slug): bool
    {
        return in_array($slug, self::slugs(), true);
    }

    public static function credits(string $slug): int
    {
        return max(0, (int) config("scraper.packages.$slug.credits", 0));
    }

    public static function price(string $slug): int
    {
        return max(0, (int) config("scraper.packages.$slug.price", 0));
    }

    public static function freeCredits(): int
    {
        return max(0, (int) config('scraper.free.credits', 100));
    }

    public static function freePlaces(): int
    {
        return max(0, (int) config('scraper.free.places', 50));
    }

    public static function packCredits(): int
    {
        return max(1, (int) config('scraper.pack.credits', 5000));
    }

    public static function packDays(): int
    {
        return max(1, (int) config('scraper.pack.days', 90));
    }

    public static function packPrice(): int
    {
        return max(0, (int) config('scraper.pack.price', 990));
    }
}
