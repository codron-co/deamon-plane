<?php

namespace App\Services\SearchConsole;

use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Cloudflare\SharedDnsZones;
use App\Services\Coolify\CoolifyDomainParser;
use Illuminate\Support\Facades\Cache;

/**
 * Which hosts' search data belongs to a site: one customer domain and its www twin.
 *
 * A domain row alone proves nothing (an operator typed it, and `verified_at` only says that
 * Plane wrote it to Coolify), so the host itself has to prove
 * that it holds this site's agent secret (HostProofProbe). A domain that still points
 * elsewhere, or at another Deamon site, cannot do that.
 */
final class SiteSearchHosts
{
    /** A proof is asked for again after a day ... */
    private const RECHECK_SECONDS = 86400;

    /** ... or a little earlier by the hourly job, before a request has to wait for it. */
    private const RENEW_SECONDS = 72000;

    /** How long the last proof stands in while the site cannot be asked. */
    private const FALLBACK_SECONDS = 604800;

    private const REFUSED_SECONDS = 300;

    private const UNKNOWN_SECONDS = 20;

    public function __construct(private readonly HostProofProbe $probe) {}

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

    /** The primary domain when it sits in one of Plane's shared zones and is this site's alone. */
    public function platformHost(Site $site): ?string
    {
        $host = CloudflareHostname::normalize((string) $site->primary_domain);

        return $host !== '' && SharedDnsZones::covers($host) && ! self::heldByAnotherSite($site, $host) ? $host : null;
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
     * A failure to ask is never taken for a "no": the last proof stands in for it, and without
     * one the caller gets a temporary error.
     *
     * @param  list<string>  $hosts
     *
     * @throws SearchConsoleException
     */
    public function isServedBy(Site $site, array $hosts): bool
    {
        $provenAt = $this->provenAt($site, $hosts);
        if ($provenAt !== null && $provenAt > now()->subSeconds(self::RECHECK_SECONDS)->getTimestamp()) {
            return true;
        }

        $answer = match (Cache::get(self::key('answer', $site, $hosts))) {
            'refused' => HostProof::Refused,
            'unknown' => HostProof::Unknown,
            default => $this->probe($site, $hosts),
        };

        return match ($answer) {
            HostProof::Proven => true,
            HostProof::Refused => false,
            HostProof::Unknown => $provenAt !== null ? true : throw SearchConsoleException::siteUnreachable(),
        };
    }

    /** No proof, or one that a request would soon have to renew itself. */
    public function isDue(Site $site): bool
    {
        $host = $this->host($site);
        if ($host === null) {
            return false;
        }
        $provenAt = $this->provenAt($site, $this->hosts($site, $host));

        return $provenAt === null || $provenAt <= now()->subSeconds(self::RENEW_SECONDS)->getTimestamp();
    }

    public function refresh(Site $site): void
    {
        $host = $this->host($site);
        if ($host !== null) {
            $this->probe($site, $this->hosts($site, $host));
        }
    }

    /**
     * @param  list<string>  $hosts
     */
    private function probe(Site $site, array $hosts): HostProof
    {
        $answer = $this->probe->check($site, $hosts);
        $proof = self::key('proof', $site, $hosts);
        $short = self::key('answer', $site, $hosts);

        match ($answer) {
            HostProof::Proven => Cache::put($proof, now()->getTimestamp(), self::FALLBACK_SECONDS) && Cache::forget($short),
            HostProof::Refused => Cache::put($short, 'refused', self::REFUSED_SECONDS) && Cache::forget($proof),
            HostProof::Unknown => Cache::put($short, 'unknown', self::UNKNOWN_SECONDS),
        };

        return $answer;
    }

    /**
     * @param  list<string>  $hosts
     */
    private function provenAt(Site $site, array $hosts): ?int
    {
        $at = Cache::get(self::key('proof', $site, $hosts));

        return is_numeric($at) ? (int) $at : null;
    }

    /**
     * @param  list<string>  $hosts
     */
    private static function key(string $kind, Site $site, array $hosts): string
    {
        return 'search-console:host-'.$kind.':'.$site->id.':'.hash('sha256', implode('|', $hosts));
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
            || Site::withTrashed()->where('primary_domain', $host)->whereKeyNot($site->id)->exists()
            || Site::mailCustomerHolding($host) instanceof Site;
    }
}
