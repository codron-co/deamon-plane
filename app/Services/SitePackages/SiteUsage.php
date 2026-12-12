<?php

namespace App\Services\SitePackages;

use App\Models\Site;

/**
 * Usage against limits for the package card and get_site_usage. Counts come
 * from the last CMS health; nothing is measured here.
 */
final class SiteUsage
{
    /** From this share of a limit the meter warns. */
    public const NEAR_PERCENT = 80;

    /**
     * `state`: ok | near | full | over | unlimited | unknown (no count, or no package to compare with).
     *
     * @return list<array{key: string, label: string, used: int|null, limit: int|null, unlimited: bool, percent: int|null, state: string}>
     */
    public static function rows(Site $site, ?SiteEntitlements $entitlements): array
    {
        $usage = $site->reportedUsage() ?? [];
        $rows = [];

        foreach (SiteLimits::keys() as $key) {
            $used = $usage[$key] ?? null;
            $limit = $entitlements?->limits[$key] ?? null;
            $unlimited = $entitlements !== null && $limit === null;

            $rows[] = [
                'key' => $key,
                'label' => SiteLimits::label($key),
                'used' => $used,
                'limit' => $limit,
                'unlimited' => $unlimited,
                'percent' => $used !== null && $limit !== null && $limit > 0 ? (int) floor($used * 100 / $limit) : null,
                'state' => match (true) {
                    $unlimited => 'unlimited',
                    $used === null || $limit === null => 'unknown',
                    $used > $limit => 'over',
                    $limit === 0 => 'ok',
                    $used === $limit => 'full',
                    $used * 100 >= $limit * self::NEAR_PERCENT => 'near',
                    default => 'ok',
                },
            ];
        }

        return $rows;
    }
}
