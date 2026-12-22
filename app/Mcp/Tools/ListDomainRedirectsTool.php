<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpModels;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Cloudflare\CloudflareHostname;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Per extra host: the "redirect to primary (301)" setting, whether Plane puts it in the
 * labels (`effective`) and, with `probe`, what the host answers right now.
 */
class ListDomainRedirectsTool extends ReadTool
{
    /** At most this many live probes per call (one request per host, no redirect follow). */
    public const PROBE_LIMIT = 40;

    public function name(): string
    {
        return 'list_domain_redirects';
    }

    public function description(): string
    {
        return 'Extra domains of one site (or every site) with their "redirect to primary (301)" setting. `effective` is false when the host is not redirected even though the setting is on (site waiting on DNS, the host\'s own zone pending). `probe: true` requests https://<host>/ once per host (no redirect follow, at most '.self::PROBE_LIMIT.' hosts) and reports status + Location: `redirect_ok` (301/308 to the primary), `duplicate` (200: the site is served twice), `other`, `error`. Change one with set_domain_redirect; roll out with bulk_sites apply_domain_redirects then deploy.';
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
        $probed = 0;
        $truncated = false;

        $rows = [];
        foreach ($sites as $site) {
            $primary = CloudflareHostname::normalize((string) $site->primary_domain);
            $effective = $site->primaryRedirectHosts();
            $hosts = [];

            foreach ($site->domains()->get() as $row) {
                if (! $row instanceof SiteDomain) {
                    continue;
                }
                $host = CloudflareHostname::host((string) $row->domain);
                if ($row->is_temporary || $host === '' || $host === $primary) {
                    continue;
                }

                $entry = [
                    'domain' => $host,
                    'redirect_to_primary' => $row->redirectsToPrimary(),
                    'effective' => in_array($host, $effective, true),
                    'note' => self::note($site, $row, in_array($host, $effective, true)),
                ];

                if ($probe) {
                    if ($probed >= self::PROBE_LIMIT) {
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
                'waiting_on_dns' => $site->isWaitingOnDns(),
                'domains' => $hosts,
            ];
        }

        return array_filter([
            'sites' => $rows,
            'probe_truncated' => $truncated ? 'Probed the first '.self::PROBE_LIMIT.' hosts; pass `site` for the rest.' : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function note(Site $site, SiteDomain $row, bool $effective): ?string
    {
        if ($effective) {
            return null;
        }
        if (! $row->redirectsToPrimary()) {
            return 'off';
        }
        if ($site->isWaitingOnDns()) {
            return 'site_waiting_on_dns';
        }
        if ($row->zonePending()) {
            return 'zone_pending';
        }

        return 'not_bound';
    }

    /**
     * @return array{status: int|null, location: string|null, verdict: string, error?: string}
     */
    public static function probe(string $host, string $primary): array
    {
        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'DeamonPlane-RedirectProbe/1.0'])
                ->get('https://'.$host.'/');
        } catch (Throwable $exception) {
            return ['status' => null, 'location' => null, 'verdict' => 'error', 'error' => mb_substr($exception->getMessage(), 0, 160)];
        }

        $status = $response->status();
        $location = $response->header('Location') ?: null;
        $locationHost = $location !== null ? CloudflareHostname::host($location) : '';

        $verdict = match (true) {
            in_array($status, [301, 308], true) && $locationHost === $primary => 'redirect_ok',
            $status === 200 => 'duplicate',
            default => 'other',
        };

        return ['status' => $status, 'location' => $location, 'verdict' => $verdict];
    }
}
