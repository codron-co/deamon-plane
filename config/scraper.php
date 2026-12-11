<?php

/*
 * Scraping credits (Google Maps business scan). Plane keeps the per-site wallet;
 * the deamon-scraper worker reserves / settles against it over /api/scraper/*.
 * Contract: deamon docs/modules/scraping.md. Prices are display / invoicing only
 * (TRY, VAT excluded); there is no payment integration here.
 */
return [
    // Secrets live in env only; never log, render or return them.
    'shared_secret' => env('SCRAPER_SHARED_SECRET'),
    'worker_url' => env('SCRAPER_WORKER_URL'),
    'service_token' => env('SCRAPER_SERVICE_TOKEN'),

    'currency' => 'TRY',
    'vat_included' => false,

    // Every site, every period, whatever its package. Consumed first.
    'free' => [
        'credits' => 100,
        'places' => 50,
    ],

    // Monthly packages (Emin, 2026-12-11). Credits do not roll over.
    'packages' => [
        'free' => ['credits' => 0, 'price' => 0],
        'starter' => ['credits' => 10000, 'price' => 1490],
        'growth' => ['credits' => 30000, 'price' => 3490],
        'pro' => ['credits' => 100000, 'price' => 8990],
    ],

    // Add-on pack: consumed after the package, soonest-expiring first.
    'pack' => [
        'credits' => 5000,
        'price' => 990,
        'days' => 90,
    ],

    // Reservations the worker never settled or released are refunded after this.
    'reservation_ttl_hours' => (int) env('SCRAPER_RESERVATION_TTL_HOURS', 24),

    // Worker API ceiling per client IP.
    'api_per_minute' => (int) env('SCRAPER_API_PER_MINUTE', 600),
];
