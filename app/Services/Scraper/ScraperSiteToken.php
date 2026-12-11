<?php

namespace App\Services\Scraper;

use App\Models\Site;

/**
 * Site token the CMS sends to the worker: hex(HMAC-SHA256(SCRAPER_SHARED_SECRET, site_slug)).
 * The worker derives the same value locally. Never log, render or return it.
 */
final class ScraperSiteToken
{
    public static function configured(): bool
    {
        return trim((string) config('scraper.shared_secret')) !== '';
    }

    public static function for(Site $site): ?string
    {
        $secret = (string) config('scraper.shared_secret');
        $slug = (string) $site->slug;
        if (trim($secret) === '' || $slug === '') {
            return null;
        }

        return hash_hmac('sha256', $slug, $secret);
    }
}
