<?php

namespace App\Services\SeoPro;

use App\Models\SeoProCall;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use App\Models\Site;
use App\Services\SearchConsole\SearchConsoleException;
use App\Services\SearchConsole\SearchScope;
use App\Services\SearchConsole\SiteSearchHosts;
use App\Services\SeoPro\Providers\EngineAnswer;
use App\Services\SitePackages\SiteEntitlements;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Paid SEO measurements of one verified site (docs/modules/seo-pro.md). Which host is measured is
 * worked out here from the site's own domain; nothing a site sends can name one.
 */
final class SeoPro
{
    public const MODULE = 'seo-pro';

    public function __construct(
        private readonly SeoProLedger $ledger,
        private readonly ProviderRegistry $providers,
        private readonly SiteSearchHosts $hosts,
    ) {}

    /** @throws SeoProException */
    public function requireAddon(Site $site): void
    {
        if (SiteEntitlements::forSite($site)?->allowsModule(self::MODULE) === false) {
            throw SeoProException::addonRequired();
        }
    }

    /** @return array<string, mixed> */
    public function status(Site $site): array
    {
        $providers = SeoProProvider::everyone();
        $spends = SeoProSetting::current()->spends();
        $ready = static fn (string $slug): bool => self::isOpen($providers[$slug], $spends);

        return [
            'providers' => [
                'keywords' => $ready(SeoProProvider::DATAFORSEO),
                'maps' => $ready(SeoProProvider::DATAFORSEO),
                'backlinks' => $ready(SeoProProvider::DATAFORSEO),
                'pagespeed' => $ready(SeoProProvider::PAGESPEED),
                'ai' => array_values(array_filter(SeoProProvider::ENGINES, $ready)),
            ],
            'credits' => $this->credits($site) + ['resets_at' => $this->ledger->resetsAt()],
            'costs' => array_map(intval(...), (array) config('seo_pro.credits')),
        ];
    }

    /**
     * @param  array{request_id: string, params: array{seeds: list<string>, limit: int}}  $request
     * @return array<string, mixed>
     */
    public function keywords(Site $site, array $request): array
    {
        ['seeds' => $seeds, 'limit' => $limit] = $request['params'];

        return $this->measure($site, 'keywords', SeoProProvider::DATAFORSEO, $request,
            fn (SeoProProvider $account): Measured => $this->providers->searchData($account)->keywords($seeds, $limit), rows: $limit);
    }

    /**
     * @param  array{request_id: string, params: array{keyword: string, device: string}}  $request
     * @return array<string, mixed>
     */
    public function rank(Site $site, array $request): array
    {
        ['keyword' => $keyword, 'device' => $device] = $request['params'];

        return $this->measure($site, 'rank', SeoProProvider::DATAFORSEO, $request,
            fn (SeoProProvider $account, array $hosts): Measured => $this->providers->searchData($account)->rank($keyword, $device, $hosts),
            hosts: fn (): array => $this->ownHosts($site));
    }

    /**
     * @param  array{request_id: string, params: array{limit: int}}  $request
     * @return array<string, mixed>
     */
    public function backlinks(Site $site, array $request): array
    {
        $limit = $request['params']['limit'];

        return $this->measure($site, 'backlinks', SeoProProvider::DATAFORSEO, $request,
            fn (SeoProProvider $account, array $hosts): Measured => $this->providers->searchData($account)->backlinks($hosts[0], $limit),
            hosts: fn (): array => $this->ownHosts($site), rows: $limit);
    }

    /**
     * @param  array{request_id: string, params: array{keyword: string, lat: float, lng: float, zoom: int, place_id: string|null, name: string|null}}  $request
     * @return array<string, mixed>
     */
    public function mapPoint(Site $site, array $request): array
    {
        $point = $request['params'];

        return $this->measure($site, 'map_point', SeoProProvider::DATAFORSEO, $request,
            fn (SeoProProvider $account): Measured => $this->providers->searchData($account)
                ->mapPoint($point['keyword'], $point['lat'], $point['lng'], $point['zoom'], $point['place_id'], $point['name']));
    }

    /**
     * @param  array{request_id: string, params: array{engine: string, question: string}}  $request
     * @return array<string, mixed>
     */
    public function answer(Site $site, array $request): array
    {
        ['engine' => $engine, 'question' => $question] = $request['params'];

        return $this->measure($site, 'ai_answer', $engine, $request,
            fn (SeoProProvider $account): Measured => $this->providers->engine($account)->ask($question));
    }

    /**
     * @param  array{request_id: string, params: array{url: string, strategy: string}}  $request
     * @return array<string, mixed>
     */
    public function pageSpeed(Site $site, array $request): array
    {
        ['url' => $url, 'strategy' => $strategy] = $request['params'];

        return $this->measure($site, 'pagespeed', SeoProProvider::PAGESPEED, $request,
            fn (SeoProProvider $account): Measured => $this->providers->pageSpeed($account)->measure($url, $strategy),
            hosts: fn (): array => $this->pageHosts($site, $url));
    }

    /**
     * The most a month of this many credits can cost: all of them spent on the dearest measurement
     * that is open now, or the daily share of the site used up every day, whichever is less.
     */
    public static function worstMonthMicros(?int $credits): int
    {
        $settings = SeoProSetting::current();
        $days = 31 * $settings->siteCapMicros();
        if ($credits === null) {
            return $days;
        }

        $dearest = 0;
        foreach (self::openMeasurements($settings->spends()) as [$kind, $account, $rows]) {
            $price = (int) config('seo_pro.credits.'.$kind);
            $dearest = $price > 0 ? max($dearest, self::estimate($kind, $account, $rows) / $price) : $dearest;
        }

        return (int) min($days, ceil($credits * $dearest));
    }

    /** @return list<array{string, SeoProProvider, int}> paid measurement, its account, the most rows it can ask for */
    private static function openMeasurements(bool $spends): array
    {
        $accounts = SeoProProvider::everyone();
        $data = $accounts[SeoProProvider::DATAFORSEO];
        $all = [['rank', $data, 0], ['map_point', $data, 0], ['keywords', $data, SeoProInput::MAX_KEYWORDS], ['backlinks', $data, SeoProInput::MAX_BACKLINKS]];
        foreach (SeoProProvider::ENGINES as $engine) {
            $all[] = ['ai_answer', $accounts[$engine], 0];
        }

        return array_values(array_filter($all, static fn (array $row): bool => self::isOpen($row[1], $spends)));
    }

    /**
     * Same order for every measurement: a stored answer first, then everything that costs nothing to
     * check, then the reservation, and only then the provider.
     *
     * @param  array{request_id: string, params: array<string, mixed>}  $request
     * @param  Closure(SeoProProvider, list<string>): Measured  $call
     * @param  (Closure(): list<string>)|null  $hosts  the site's own hosts, when the measurement is about them
     * @return array<string, mixed>
     *
     * @throws SeoProException
     */
    private function measure(Site $site, string $kind, string $provider, array $request, Closure $call, ?Closure $hosts = null, int $rows = 0): array
    {
        $hash = hash('sha256', $kind.'|'.json_encode($request['params'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $known = $this->ledger->known($site, $request['request_id'], $hash);
        if ($known !== null) {
            return $this->answered($site, $known);
        }

        $account = SeoProProvider::named($provider);
        if (! self::isOpen($account, SeoProSetting::current()->spends())) {
            throw SeoProException::notConfigured();
        }
        $own = $hosts === null ? [] : $hosts();

        $slots = $this->slots($site);
        try {
            $reserved = $this->ledger->reserve($site, $request['request_id'], $hash, $kind, $provider,
                max(0, (int) config('seo_pro.credits.'.$kind)), $this->limit($site), self::estimate($kind, $account, $rows));
            if (is_array($reserved)) {
                return $this->answered($site, $reserved);
            }

            return $this->answered($site, $this->run($reserved, $account, $call, $own));
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    /**
     * @param  Closure(SeoProProvider, list<string>): Measured  $call
     * @param  list<string>  $hosts
     * @return array<string, mixed>
     *
     * @throws SeoProException
     */
    private function run(SeoProCall $reserved, SeoProProvider $account, Closure $call, array $hosts): array
    {
        try {
            $measured = $call($account, $hosts);
            if (self::quotes($measured->data, $account)) {
                throw new ProviderException('invalid_response', $measured->costUsd);
            }
            $this->ledger->settle($reserved, $measured->data, $measured->costUsd);
        } catch (ProviderException $exception) {
            $this->ledger->release($reserved, $exception->costUsd);
            if ($exception->error === 'page_failed') {
                throw SeoProException::provider('Google bu sayfayı açıp ölçemedi. Sayfanın herkese açık olduğundan emin olup yeniden deneyin.');
            }
            // Paid and answered, only without text: nothing is wrong with the account.
            if ($exception->error === ProviderException::EMPTY_ANSWER) {
                throw SeoProException::noAnswer();
            }
            $account->recordError($exception->error);

            throw SeoProException::provider();
        } catch (Throwable $exception) {
            // Plane's own fault: the site pays nothing, the estimate stays booked.
            $this->ledger->release($reserved, null);

            throw $exception;
        }
        $account->recordSuccess();

        return $measured->data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function answered(Site $site, array $data): array
    {
        return $data + ['credits' => $this->credits($site)];
    }

    /** @return array{limit: int|null, used: int} */
    private function credits(Site $site): array
    {
        return ['limit' => $this->limit($site), 'used' => $this->ledger->used($site)];
    }

    /** Credits a month; without a package that names them there are none. null = unlimited. */
    private function limit(Site $site): ?int
    {
        $limits = SiteEntitlements::forSite($site)?->moduleLimits[self::MODULE] ?? [];

        return array_key_exists('credits_monthly', $limits) ? $limits['credits_monthly'] : 0;
    }

    private static function isOpen(SeoProProvider $account, bool $spends): bool
    {
        return $account->isReady() && ($spends || ! $account->isPaid());
    }

    private static function estimate(string $kind, SeoProProvider $account, int $rows): int
    {
        $price = (array) config('seo_pro.estimates.'.$kind);
        $usd = $kind === 'ai_answer' ? EngineAnswer::estimate($account) : (float) $price['call'] + $rows * (float) ($price['row'] ?? 0);

        return (int) ceil(round($usd * 1_000_000, 3));
    }

    /**
     * The customer domain and its www twin, proven by the host itself.
     *
     * @return non-empty-list<string>
     *
     * @throws SeoProException
     */
    private function ownHosts(Site $site): array
    {
        $host = $this->hosts->host($site);
        $hosts = $host === null ? [] : $this->hosts->hosts($site, $host);
        try {
            if ($hosts === [] || ! $this->hosts->isServedBy($site, $hosts)) {
                throw SeoProException::validation('Sitenizin kendi alan adı henüz doğrulanamadı.');
            }
        } catch (SearchConsoleException) {
            throw SeoProException::provider('Sitenize şu anda ulaşılamadığı için alan adı doğrulanamadı. Biraz sonra yeniden deneyin.');
        }

        return $hosts;
    }

    /**
     * Own hosts for a page test; the platform host counts while it is the site's primary domain.
     *
     * @return list<string>
     *
     * @throws SeoProException
     */
    private function pageHosts(Site $site, string $url): array
    {
        $foreign = static fn (): SeoProException => SeoProException::validation('Yalnız kendi sitenizdeki adresler ölçülebilir.');
        if (! in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)) {
            throw $foreign();
        }

        // Plane's own DNS answers for a platform host, so it needs no proof.
        $platform = $this->hosts->platformHost($site);
        if ($platform !== null && (new SearchScope('', [$platform]))->owns($url)) {
            return [$platform];
        }

        $host = $this->hosts->host($site);
        if ($host === null || ! (new SearchScope('', $this->hosts->hosts($site, $host)))->owns($url)) {
            throw $foreign();
        }

        return $this->ownHosts($site);
    }

    /**
     * Does the answer contain the key it was fetched with? Then it goes nowhere.
     *
     * @param  array<string, mixed>  $data
     */
    private static function quotes(array $data, SeoProProvider $account): bool
    {
        $text = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return str_contains($text, (string) $account->secret);
    }

    /**
     * A few calls at a time, so the panel and the other site APIs always have PHP processes left.
     *
     * @return list<Lock>
     *
     * @throws SeoProException
     */
    private function slots(Site $site): array
    {
        $own = $this->freeSlot('seo-pro:slot:site:'.$site->id.':', (int) config('seo_pro.concurrent_calls_per_site'));
        $shared = $own === null ? null : $this->freeSlot('seo-pro:slot:', (int) config('seo_pro.concurrent_calls'));
        if ($own === null || $shared === null) {
            $own?->release();

            throw SeoProException::rateLimited('Şu anda başka ölçümler sürüyor. Biraz sonra yeniden deneyin.', 10);
        }

        return [$own, $shared];
    }

    private function freeSlot(string $prefix, int $count): ?Lock
    {
        for ($i = 0; $i < max(1, $count); $i++) {
            $lock = Cache::lock($prefix.$i, SeoProLedger::RUN_SECONDS);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
