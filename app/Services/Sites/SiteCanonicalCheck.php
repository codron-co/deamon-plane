<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Cloudflare\CloudflareHostname;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads where the CMS sends the primary host: one GET on https://<primary>/ without
 * following redirects (5 s). A 2xx means the CMS's canonical_host is the primary; a 3xx
 * to another host means the CMS canonical is that host (e.g. www.<primary>), so Plane
 * must not add its own redirects (they would loop). An error keeps what was known.
 * Traefik never redirects the primary, so the answer is the CMS's.
 */
class SiteCanonicalCheck
{
    public const TIMEOUT_SECONDS = 5;

    public function refresh(Site $site): ?string
    {
        $primary = CloudflareHostname::normalize((string) $site->primary_domain);
        if ($primary === '' || $site->isWaitingOnDns() || preg_match('/^[a-z0-9.-]+$/', $primary) !== 1) {
            return $site->cms_canonical_host;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(3)
                ->withUserAgent('Deamon-Plane-CanonicalCheck/1')
                ->withOptions(['allow_redirects' => false])
                ->get('https://'.$primary.'/');
        } catch (Throwable) {
            return $site->cms_canonical_host;
        }

        $status = $response->status();
        $canonical = match (true) {
            $status >= 200 && $status < 300 => $primary,
            $status >= 300 && $status < 400 => CloudflareHostname::host((string) $response->header('Location')) ?: null,
            default => null,
        };
        if ($canonical === null) {
            return $site->cms_canonical_host;
        }

        $site->forceFill([
            'cms_canonical_host' => $canonical,
            'cms_canonical_checked_at' => now(),
        ])->save();

        return $canonical;
    }
}
