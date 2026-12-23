<?php

namespace App\Services\SearchConsole;

use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Cloudflare\SharedDnsZones;
use App\Services\Coolify\CoolifyDomainParser;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Which hosts' search data belongs to a site: one customer domain and its www twin.
 *
 * A domain row alone proves nothing (an operator typed it, and `verified_at` only says that
 * Plane wrote it to Coolify), so the host itself has to answer the health call signed with
 * this site's own secret. A domain that still points elsewhere, or at another Deamon site,
 * cannot do that.
 */
final class SiteSearchHosts
{
    private const PROVEN_SECONDS = 86400;

    private const UNPROVEN_SECONDS = 300;

    /** The customer domain without www; null when the site only has platform hosts. */
    public function host(Site $site): ?string
    {
        $candidates = [
            (string) $site->primary_domain,
            ...$site->domains()->where('is_temporary', false)->orderByDesc('is_primary')->orderBy('id')->pluck('domain')->all(),
        ];
        $temporary = CloudflareHostname::normalize((string) $site->temporary_domain);

        foreach ($candidates as $candidate) {
            $host = CloudflareHostname::normalize((string) $candidate);
            if ($host !== $temporary && self::isCustomerHost($host)) {
                // Never fall through to another domain because this one belongs to somebody else.
                return self::heldByAnotherSite($site, $host) ? null : $host;
            }
        }

        return null;
    }

    /**
     * The host and its www twin, unless another site has the twin.
     *
     * @return list<string>
     */
    public function hosts(Site $site, string $host): array
    {
        $www = 'www.'.$host;

        return self::heldByAnotherSite($site, $www) ? [$host] : [$host, $www];
    }

    /**
     * @param  list<string>  $hosts
     */
    public function isServedBy(Site $site, array $hosts): bool
    {
        $key = 'search-console:host-proof:'.$site->id.':'.hash('sha256', implode('|', $hosts));
        $known = Cache::get($key);
        if (is_bool($known)) {
            return $known;
        }

        $proven = false;
        foreach ($hosts as $host) {
            if ($this->answersFor($site, $host)) {
                $proven = true;
                break;
            }
        }
        Cache::put($key, $proven, $proven ? self::PROVEN_SECONDS : self::UNPROVEN_SECONDS);

        return $proven;
    }

    private function answersFor(Site $site, string $host): bool
    {
        if (! $site->hasAgentSecret()) {
            return false;
        }

        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, '');
        try {
            // No redirects: a foreign domain that forwards to this site is not this site.
            $response = Http::timeout(5)->connectTimeout(3)
                ->acceptJson()
                ->withHeaders($signed['headers'])
                ->withOptions(['allow_redirects' => false])
                ->get('https://'.$host.ControlPlaneAgentContract::healthPath());
        } catch (ConnectionException) {
            return false;
        }

        $version = $response->status() === 200 ? $response->json('deamon_version') : null;

        return is_string($version) && $version !== '';
    }

    private static function isCustomerHost(string $host): bool
    {
        return preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]\z/', $host) === 1
            && strlen($host) <= 253
            && CloudflareHostname::apex($host) !== ''
            && ! SharedDnsZones::covers($host)
            && ! CoolifyDomainParser::isGeneratedWildcardHost($host);
    }

    /** Archived sites keep their domains, so they count too. */
    private static function heldByAnotherSite(Site $site, string $host): bool
    {
        return SiteDomain::query()->where('domain', $host)->where('site_id', '!=', $site->id)->exists()
            || Site::withTrashed()->where('primary_domain', $host)->whereKeyNot($site->id)->exists();
    }
}
