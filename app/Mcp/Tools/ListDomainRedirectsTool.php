<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpModels;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Cloudflare\CloudflareHostname;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Per extra host: the "redirect to primary (301)" setting, whether Plane puts it in the
 * labels (`effective`) and, with `probe`, what the host answers right now.
 */
class ListDomainRedirectsTool extends ReadTool
{
    /** At most this many live probes for one site (one request per host, no redirect follow). */
    public const PROBE_LIMIT = 40;

    /** At most this many live probes when every site is listed. */
    public const FLEET_PROBE_LIMIT = 10;

    /** Whole-request budget per probed host. */
    public const PROBE_TIMEOUT_SECONDS = 5;

    public function name(): string
    {
        return 'list_domain_redirects';
    }

    public function description(): string
    {
        return 'Extra domains of one site (or every site) with their "redirect to primary (301)" setting. `note` says why a host is not redirected: off, kill_switch, site_waiting_on_dns, canonical_mismatch (the CMS sends the primary to another host: no redirect is written for the site), canonical_unknown (www twin left to the CMS until its canonical is read), zone_pending, temporary. `probe: true` requests https://<host>/ once per host (no redirect follow, 5 s, at most '.self::PROBE_LIMIT.' hosts for one site, '.self::FLEET_PROBE_LIMIT.' without `site`) and reports status, Location, `source` (traefik | cms | unknown: who answered) and `verdict`: `redirect_ok` (301/308 to the primary), `duplicate` (200: the site is served twice), `other`, `error`. Change one with set_domain_redirect; roll out with bulk_sites apply_domain_redirects then deploy.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'site' => ['type' => 'string', 'description' => 'Site slug, domain or id. Omit for every site with extra domains.'],
            'probe' => ['type' => 'boolean', 'default' => false, 'description' => 'Also request each host live.'],
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $single = trim((string) ($arguments['site'] ?? '')) !== '';
        $sites = $single
            ? collect([McpModels::site($arguments['site'])])
            : Site::query()->whereHas('domains', fn ($query) => $query->where('is_primary', false)->where('is_temporary', false))->orderBy('slug')->get();
        $probe = (bool) ($arguments['probe'] ?? false);
        $limit = $single ? self::PROBE_LIMIT : self::FLEET_PROBE_LIMIT;
        $probed = 0;
        $truncated = false;

        $rows = [];
        foreach ($sites as $site) {
            $primary = CloudflareHostname::normalize((string) $site->primary_domain);
            $states = $site->primaryRedirectStates();
            $hosts = [];

            foreach ($site->domains()->get() as $row) {
                if (! $row instanceof SiteDomain) {
                    continue;
                }
                $host = CloudflareHostname::host((string) $row->domain);
                if ($row->is_temporary || $host === '' || $host === $primary) {
                    continue;
                }

                $reason = array_key_exists($host, $states) ? $states[$host] : 'not_bound';
                $entry = [
                    'domain' => $host,
                    'redirect_to_primary' => $row->redirectsToPrimary(),
                    'effective' => $reason === null,
                    'note' => $reason,
                ];

                if ($probe) {
                    if ($probed >= $limit) {
                        $truncated = true;
                    } else {
                        $entry['probe'] = self::probe($host, $primary);
                        $probed++;
                    }
                }

                $hosts[] = $entry;
            }

            $rows[] = [
                'site' => $site->slug,
                'primary_domain' => $primary,
                'cms_canonical_host' => $site->cms_canonical_host,
                'waiting_on_dns' => $site->isWaitingOnDns(),
                'domains' => $hosts,
            ];
        }

        return array_filter([
            'sites' => $rows,
            'probe_truncated' => $truncated ? 'Probed the first '.$limit.' hosts; pass `site` for the rest.' : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * `source`: a Traefik redirect answers text/plain with no cookie; the CMS (Laravel)
     * sets cookies / `Cache-Control: private` and its redirect body says "Redirecting to".
     *
     * @return array{status: int|null, location: string|null, source: string, verdict: string, error?: string}
     */
    public static function probe(string $host, string $primary): array
    {
        try {
            $response = Http::timeout(self::PROBE_TIMEOUT_SECONDS)
                ->connectTimeout(3)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'DeamonPlane-RedirectProbe/1.0'])
                ->get('https://'.$host.'/');
        } catch (Throwable $exception) {
            return ['status' => null, 'location' => null, 'source' => 'unknown', 'verdict' => 'error', 'error' => mb_substr($exception->getMessage(), 0, 160)];
        }

        $status = $response->status();
        $location = $response->header('Location') ?: null;
        $locationHost = $location !== null ? CloudflareHostname::host($location) : '';

        $verdict = match (true) {
            in_array($status, [301, 308], true) && $locationHost === $primary => 'redirect_ok',
            $status === 200 => 'duplicate',
            default => 'other',
        };

        return ['status' => $status, 'location' => $location, 'source' => self::source($response), 'verdict' => $verdict];
    }

    private static function source(Response $response): string
    {
        $cacheControl = strtolower($response->header('Cache-Control'));
        if ($response->header('Set-Cookie') !== '' || str_contains($cacheControl, 'private') || str_contains($response->body(), 'Redirecting to')) {
            return 'cms';
        }
        if ($response->status() >= 300 && $response->status() < 400 && str_starts_with(strtolower($response->header('Content-Type')), 'text/plain')) {
            return 'traefik';
        }

        return 'unknown';
    }
}
