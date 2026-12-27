<?php

namespace App\Services\SearchConsole;

use App\Models\SearchConsoleSetting;
use App\Models\Site;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\SitePackages\SiteEntitlements;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Search data of one verified site. The property is worked out here from the site's own
 * domain; nothing a site sends can name one (docs/modules/search-console.md).
 */
final class SiteSearchConsole
{
    public const MODULE = 'seo-plus';

    /** What the CMS uses as well when the package does not say. */
    public const DEFAULT_INSPECTIONS_DAILY = 10;

    /** The CMS sends at most 6 a day; this only stops a site that misbehaves. */
    public const SITEMAP_SUBMITS_DAILY = 12;

    private const RESULT_SECONDS = 3600;

    private const PROPERTIES_SECONDS = 600;

    public function __construct(
        private readonly SearchConsoleClient $client,
        private readonly SiteSearchHosts $hosts,
    ) {}

    /** @throws SearchConsoleException */
    public function requireAddon(Site $site): void
    {
        if (SiteEntitlements::forSite($site)?->allowsModule(self::MODULE) === false) {
            throw SearchConsoleException::addonRequired();
        }
    }

    /**
     * @return array{connected: bool, property: string|null, host: string|null, reason: string|null}
     */
    public function status(Site $site): array
    {
        $host = $this->hosts->host($site);
        $answer = static fn (bool $connected, ?string $property, ?string $reason): array => [
            'connected' => $connected, 'property' => $property, 'host' => $host, 'reason' => $reason,
        ];

        try {
            return $answer(true, $this->scope($site)->property, null);
        } catch (SearchConsoleException $exception) {
            return match ($exception->error) {
                'not_connected' => $answer(false, null, 'not_connected'),
                'property_missing' => $answer(true, null, 'property_missing'),
                // Google or the site did not answer: connected, the property is not known right now.
                default => $answer(true, null, null),
            };
        }
    }

    /**
     * @param  array{startDate: string, endDate: string, dimensions: list<string>, rowLimit: int, startRow: int}  $query
     * @return list<array{keys: list<string>, clicks: int, impressions: int, ctr: float, position: float}>
     */
    public function query(Site $site, array $query): array
    {
        $scope = $this->scope($site);

        return $this->remember($site, $scope, 'query', $query, function () use ($scope, $query): array {
            $rows = $this->client->query($scope->property, $query + [
                'dimensionFilterGroups' => [[
                    'groupType' => 'and',
                    'filters' => [['dimension' => 'page', 'operator' => 'includingRegex', 'expression' => $scope->pagePattern()]],
                ]],
            ]);

            $page = array_search('page', $query['dimensions'], true);
            $clean = [];
            foreach ($rows as $row) {
                $keys = array_map(strval(...), array_values(array_filter((array) ($row['keys'] ?? []), is_scalar(...))));
                // Google already filtered; a page of somebody else never leaves Plane anyway.
                if ($page !== false && ! $scope->owns($keys[$page] ?? null)) {
                    continue;
                }
                $clean[] = [
                    'keys' => $keys,
                    'clicks' => (int) round((float) ($row['clicks'] ?? 0)),
                    'impressions' => (int) round((float) ($row['impressions'] ?? 0)),
                    'ctr' => (float) ($row['ctr'] ?? 0),
                    'position' => (float) ($row['position'] ?? 0),
                ];
            }

            return $clean;
        });
    }

    /**
     * @return array<string, string|null>
     */
    public function inspect(Site $site, string $url): array
    {
        $scope = $this->scope($site);
        if (! $scope->owns($url) || ! in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)) {
            throw SearchConsoleException::validation('Yalnız kendi sitenizdeki adresler denetlenebilir.');
        }
        if (! $scope->covers($url)) {
            throw SearchConsoleException::validation('Bu adres sitenin Search Console mülkünün dışında: '.$scope->property);
        }

        return $this->remember($site, $scope, 'inspect', ['url' => $url], function () use ($site, $scope, $url): array {
            $release = $this->takeInspection($site);
            try {
                $result = $this->client->inspect($scope->property, $url);
            } catch (SearchConsoleException $exception) {
                $release();

                throw $exception;
            }

            $text = static fn (string $key): ?string => is_string($result[$key] ?? null) && $result[$key] !== '' ? $result[$key] : null;

            return [
                'verdict' => $text('verdict'),
                'coverage_state' => $text('coverageState'),
                'robots_txt_state' => $text('robotsTxtState'),
                'indexing_state' => $text('indexingState'),
                'page_fetch_state' => $text('pageFetchState'),
                'google_canonical' => $text('googleCanonical'),
                'user_canonical' => $text('userCanonical'),
                'last_crawl_time' => $text('lastCrawlTime'),
            ];
        });
    }

    /**
     * @return list<array{path: string, last_submitted: string|null, last_downloaded: string|null, is_pending: bool, errors: int, warnings: int}>
     */
    public function sitemaps(Site $site): array
    {
        $scope = $this->scope($site);

        return $this->remember($site, $scope, 'sitemaps', [], function () use ($scope): array {
            $sitemaps = [];
            foreach ($this->client->sitemaps($scope->property) as $row) {
                $path = $row['path'] ?? null;
                if (! is_string($path) || ! $scope->owns($path)) {
                    continue;
                }
                $sitemaps[] = [
                    'path' => $path,
                    'last_submitted' => is_string($row['lastSubmitted'] ?? null) ? $row['lastSubmitted'] : null,
                    'last_downloaded' => is_string($row['lastDownloaded'] ?? null) ? $row['lastDownloaded'] : null,
                    'is_pending' => ($row['isPending'] ?? false) === true,
                    // int64 values are strings in Google's JSON.
                    'errors' => (int) ($row['errors'] ?? 0),
                    'warnings' => (int) ($row['warnings'] ?? 0),
                ];
            }

            return $sitemaps;
        });
    }

    /** Submits the site's own sitemap to Google again. */
    public function submitSitemap(Site $site, string $url): void
    {
        $scope = $this->scope($site);
        if (! $scope->owns($url) || ! $scope->covers($url)) {
            throw SearchConsoleException::validation('Yalnız kendi sitenizin site haritası gönderilebilir.');
        }
        if (self::cannotWrite()) {
            throw SearchConsoleException::writeNotAllowed();
        }

        $release = $this->count('sitemap-submits', $site, self::SITEMAP_SUBMITS_DAILY, 'Bugünkü site haritası gönderim sınırına ulaşıldı.');
        try {
            $sent = $this->client->submitSitemap($scope->property, $url);
        } catch (SearchConsoleException $exception) {
            $release();
            if ($exception->error === 'property_missing') {
                Cache::forget($this->propertiesKey());
            }

            throw $exception;
        }
        if (! $sent) {
            $release();
            Cache::put(self::readOnlyKey(), true, now()->addDays(7));

            throw SearchConsoleException::writeNotAllowed();
        }

        Cache::forget($this->answerKey($site, $scope, 'sitemaps', []));
    }

    /** Google refused a submission because the account was connected for reading only; a new connection starts clean. */
    public static function cannotWrite(): bool
    {
        return Cache::has(self::readOnlyKey());
    }

    private static function readOnlyKey(): string
    {
        return 'search-console:read-only:'.hash('sha256', self::connection());
    }

    /** @throws SearchConsoleException */
    private function scope(Site $site): SearchScope
    {
        if (! SearchConsoleSetting::current()->isConnected()) {
            throw SearchConsoleException::notConnected();
        }

        $host = $this->hosts->host($site);
        if ($host === null) {
            throw SearchConsoleException::propertyMissing();
        }

        $hosts = $this->hosts->hosts($site, $host);
        $scope = SearchScope::find(
            $host,
            $hosts,
            Cache::remember($this->propertiesKey(), self::PROPERTIES_SECONDS, fn (): array => $this->client->properties()),
            CloudflareHostname::host((string) $site->cms_canonical_host),
            array_slice(CloudflareHostname::zoneCandidates($host), 1),
        );
        if ($scope === null || ! $this->hosts->isServedBy($site, $hosts)) {
            throw SearchConsoleException::propertyMissing();
        }

        return $scope;
    }

    /**
     * Same question, same answer for an hour: all sites share one Google quota. Errors are not kept.
     *
     * @template T of array
     *
     * @param  array<string, mixed>  $question
     * @param  Closure(): T  $ask
     * @return T
     */
    private function remember(Site $site, SearchScope $scope, string $kind, array $question, Closure $ask): array
    {
        try {
            return Cache::remember($this->answerKey($site, $scope, $kind, $question), self::RESULT_SECONDS, $ask);
        } catch (SearchConsoleException $exception) {
            if ($exception->error === 'property_missing') {
                Cache::forget($this->propertiesKey());
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $question
     */
    private function answerKey(Site $site, SearchScope $scope, string $kind, array $question): string
    {
        return 'search-console:'.$kind.':'.$site->id.':'.hash('sha256', (string) json_encode([
            self::connection(), $scope->property, $scope->hosts, $question,
        ]));
    }

    private function propertiesKey(): string
    {
        return 'search-console:properties:'.hash('sha256', self::connection());
    }

    /** Another Google account must not be answered from the old one's cache. */
    private static function connection(): string
    {
        $settings = SearchConsoleSetting::current();

        return $settings->id.'|'.$settings->connected_at?->getTimestamp().'|'.$settings->account_email;
    }

    /**
     * Counts one inspection of today; the returned callback gives it back when Google did not do it.
     *
     * @return Closure(): void
     */
    private function takeInspection(Site $site): Closure
    {
        $limits = SiteEntitlements::forSite($site)?->moduleLimits[self::MODULE] ?? [];
        $limit = array_key_exists('inspections_daily', $limits) ? $limits['inspections_daily'] : self::DEFAULT_INSPECTIONS_DAILY;
        if ($limit === null) {
            return static fn (): null => null;
        }

        return $this->count('inspections', $site, $limit, 'Bugünkü adres denetimi sınırına ulaşıldı ('.$limit.'). Yarın yeniden deneyin.');
    }

    /**
     * @return Closure(): void
     */
    private function count(string $kind, Site $site, int $limit, string $message): Closure
    {
        $key = 'search-console:'.$kind.':'.$site->id.':'.now()->format('Y-m-d');
        Cache::add($key, 0, now()->addDay()->endOfDay());
        if ((int) Cache::increment($key) > $limit) {
            Cache::decrement($key);

            throw SearchConsoleException::rateLimited($message);
        }

        return static function () use ($key): void {
            Cache::decrement($key);
        };
    }
}
