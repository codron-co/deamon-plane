<?php

namespace App\Services\DeamonMcp;

use App\Enums\CmsPublishStatus;
use App\Enums\SiteStatus;
use App\Models\DeamonMcpSiteClient;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Agent\ControlPlaneAgentContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Which customer sites the gateway may talk to, and at which origin. A site is found only by a
 * host Plane already has for it (primary or attached domain, never a temporary preview); the MCP
 * origin comes from the site's own protected resource document and must again be one of those
 * hosts over https. Nothing the client sends ever becomes a URL.
 */
final class DeamonMcpSiteDirectory
{
    /** Re-read the site's protected resource document after this long. */
    public const PROBE_TTL_HOURS = 24;

    public const PROBE_PATH = '/.well-known/oauth-protected-resource/mcp/admin';

    /**
     * "https://www.izyem.com/path" → "izyem.com". Null when it is not a plausible host name.
     */
    public static function normalizeHost(string $input): ?string
    {
        $value = strtolower(trim($input));
        if ($value === '' || strlen($value) > 255) {
            return null;
        }

        $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = (string) preg_replace('#[/?\#].*$#', '', $value);
        $value = (string) preg_replace('#^[^@]*@#', '', $value);
        $value = (string) preg_replace('#:\d+$#', '', $value);
        $value = rtrim($value, '.');

        if (str_starts_with($value, 'www.')) {
            $value = substr($value, 4);
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $value) === 1) {
            $ascii = idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $value = is_string($ascii) ? $ascii : '';
        }

        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    public function find(string $input): ?Site
    {
        $host = self::normalizeHost($input);
        if ($host === null) {
            return null;
        }

        $candidates = [$host, 'www.'.$host];

        $site = Site::query()->whereIn('primary_domain', $candidates)->first();
        if ($site instanceof Site) {
            return $site;
        }

        $domain = SiteDomain::query()
            ->whereIn('domain', $candidates)
            ->where('is_temporary', false)
            ->first();
        $site = $domain?->site;

        return $site instanceof Site ? $site : null;
    }

    /**
     * Null when the site may be linked, otherwise a reason code (never shown to the customer
     * in detail: the page says only that the address is not an eligible Deamon site).
     */
    public function ineligibility(Site $site): ?string
    {
        if ($site->status !== SiteStatus::Active) {
            return 'site_not_active';
        }

        if ($site->cms_site_status !== CmsPublishStatus::Published) {
            return 'site_not_published';
        }

        $version = $site->reportedDeamonVersion();
        if ($version !== null && version_compare(ltrim($version, 'vV'), ControlPlaneAgentContract::MCP_GATEWAY_MIN_VERSION, '<')) {
            return 'cms_too_old';
        }

        return null;
    }

    /**
     * Hosts Plane knows for the site (primary first), without temporary previews.
     *
     * @return list<string>
     */
    public static function hostsOf(Site $site): array
    {
        $hosts = [strtolower((string) $site->primary_domain)];
        foreach ($site->domains()->where('is_temporary', false)->pluck('domain') as $domain) {
            $hosts[] = strtolower((string) $domain);
        }

        return array_values(array_unique(array_filter($hosts)));
    }

    public static function hostBelongsTo(Site $site, string $host): bool
    {
        return in_array(strtolower($host), self::hostsOf($site), true);
    }

    /**
     * The verified MCP origin of an eligible site, probing it when unknown or stale.
     *
     * @throws DeamonMcpSiteException
     */
    public function siteClient(Site $site, bool $forceProbe = false): DeamonMcpSiteClient
    {
        $reason = $this->ineligibility($site);
        if ($reason !== null) {
            throw new DeamonMcpSiteException($reason);
        }

        $row = DeamonMcpSiteClient::query()->where('site_id', $site->id)->first();
        $fresh = $row instanceof DeamonMcpSiteClient
            && $row->checked_at !== null
            && $row->checked_at->gt(now()->subHours(self::PROBE_TTL_HOURS))
            && self::hostBelongsTo($site, (string) parse_url($row->base_url, PHP_URL_HOST));

        if ($fresh && ! $forceProbe) {
            return $row;
        }

        [$base, $resource] = $this->probe($site);

        $row ??= new DeamonMcpSiteClient(['site_id' => $site->id]);
        if ($row->exists && $row->base_url !== $base) {
            // Another origin is another OAuth server: the old client id means nothing there.
            $row->client_id = null;
            $row->registered_at = null;
            $row->last_token_at = null;
        }
        $row->fill(['base_url' => $base, 'resource' => $resource, 'checked_at' => now()])->save();

        return $row;
    }

    /**
     * @return array{0: string, 1: string} [origin, resource]
     *
     * @throws DeamonMcpSiteException
     */
    private function probe(Site $site): array
    {
        $primary = strtolower((string) $site->primary_domain);
        $hosts = array_values(array_unique(array_filter([$primary, str_starts_with($primary, 'www.') ? substr($primary, 4) : 'www.'.$primary])));

        foreach ($hosts as $host) {
            try {
                $response = Http::withoutRedirecting()
                    ->acceptJson()
                    ->connectTimeout(5)
                    ->timeout(8)
                    ->get('https://'.$host.self::PROBE_PATH);
            } catch (ConnectionException) {
                continue;
            }

            if (! $response->successful()) {
                continue;
            }

            $resource = $response->json('resource');
            $servers = $response->json('authorization_servers');
            if (! is_string($resource) || ! is_array($servers) || ! is_string($servers[0] ?? null)) {
                continue;
            }

            $parts = parse_url($resource);
            if (! is_array($parts)
                || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
                || isset($parts['port']) || isset($parts['user']) || isset($parts['query'])
                || rtrim((string) ($parts['path'] ?? ''), '/') !== '/mcp/admin'
                || ! self::hostBelongsTo($site, (string) ($parts['host'] ?? ''))) {
                continue;
            }

            $origin = 'https://'.strtolower((string) $parts['host']);
            if (rtrim($servers[0], '/') !== $origin) {
                continue;
            }

            return [$origin, $origin.'/mcp/admin'];
        }

        throw new DeamonMcpSiteException('mcp_not_available');
    }
}
