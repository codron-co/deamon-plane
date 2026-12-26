<?php

namespace App\Services\Cloudflare;

use App\Services\SiteOrders\SiteOrderAddress;

/**
 * Shared demo / test zones (`ops.cloudflare.shared_zones`, default
 * `sitedemo.tr,testdomain.tr`). Many sites live as subdomains of one Free
 * Cloudflare zone there, and a Free zone holds 200 records. On these zones a
 * site gets no CoMail mail records, and no own A record while the zone's `*`
 * record already answers for its host.
 *
 * Hosts handed out by a site order (`<name>.sitehemen.com`) are treated the same way, one by one:
 * the zone itself and older subdomain sites on it are not shared.
 */
final class SharedDnsZones
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $raw = config('ops.cloudflare.shared_zones', []);
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        $zones = [];
        foreach ($items as $item) {
            $zone = CloudflareHostname::host((string) $item);
            if ($zone !== '') {
                $zones[] = $zone;
            }
        }

        return array_values(array_unique($zones));
    }

    /**
     * The shared zone a host sits in (the zone itself or any name under it), else null.
     */
    public static function covering(string $host): ?string
    {
        $host = CloudflareHostname::host($host);
        if ($host === '') {
            return null;
        }

        foreach (self::all() as $zone) {
            if ($host === $zone || str_ends_with($host, '.'.$zone)) {
                return $zone;
            }
        }

        return SiteOrderAddress::domainOf($host);
    }

    public static function covers(string $host): bool
    {
        return self::covering($host) !== null;
    }
}
