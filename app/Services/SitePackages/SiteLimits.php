<?php

namespace App\Services\SitePackages;

/**
 * The eight limits of the entitlement contract, in contract order. Everywhere
 * null means unlimited and 0 means "none allowed".
 */
final class SiteLimits
{
    /** contract key => site_packages column */
    public const COLUMNS = [
        'pages' => 'page_limit',
        'languages' => 'language_limit',
        'products' => 'product_limit',
        'sellable_products' => 'sellable_product_limit',
        'blog_posts' => 'blog_post_limit',
        'forms' => 'form_limit',
        'admins' => 'admin_limit',
        'storage_mb' => 'storage_mb',
    ];

    public const MAX = 100_000_000;

    /** Module, package and add-on slugs, the same pattern the CMS checks (`product_reviews` has an underscore; no dots). */
    public const MODULE_PATTERN = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/';

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::COLUMNS);
    }

    public static function label(string $key): string
    {
        return (string) __('site_packages.limits.'.$key);
    }

    /**
     * Number for people: unlimited, megabytes as MB / GB, otherwise grouped digits.
     */
    public static function format(string $key, ?int $value): string
    {
        if ($value === null) {
            return (string) __('site_packages.unlimited');
        }

        if ($key === 'storage_mb') {
            return $value >= 1024
                ? rtrim(rtrim(number_format($value / 1024, 1, ',', '.'), '0'), ',').' GB'
                : number_format($value, 0, ',', '.').' MB';
        }

        return number_format($value, 0, ',', '.');
    }

    /**
     * @param  iterable<mixed>  $slugs
     * @return list<string>
     */
    public static function cleanModules(iterable $slugs): array
    {
        $clean = [];
        foreach ($slugs as $slug) {
            if (is_string($slug) && preg_match(self::MODULE_PATTERN, $slug) === 1) {
                $clean[$slug] = true;
            }
        }

        $clean = array_map('strval', array_keys($clean));
        sort($clean);

        return $clean;
    }
}
