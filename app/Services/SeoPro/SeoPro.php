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

    /** Pool of credits => its key in the module limits. */
    private const POOLS = [SeoProLedger::GENERAL => 'credits_monthly', SeoProLedger::LIVE => 'live_credits_monthly'];

    /** A waiting task is asked for at most this often, and by one process at a time. */
    private const ASK_SECONDS = 30;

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
            'live_credits' => $this->credits($site, SeoProLedger::LIVE) + ['resets_at' => $this->ledger->resetsAt()],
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
     * Live: the answer comes with this call. Queued: `state: queued` until the provider is done; the
     * site asks again with the same body. A CMS that sends no speed measures live and pays from the
     * general pool, as it did before there were two.
     *
     * @param  array{request_id: string, params: array{keyword: string, device: string}, speed: 'live'|'queued'|null}  $request
     * @return array<string, mixed>
     */
    public function rank(Site $site, array $request): array
    {
        ['keyword' => $keyword, 'device' => $device] = $request['params'];
        $kind = $request['speed'] === 'queued' ? 'rank_queued' : 'rank';

        return $this->measure($site, $kind, SeoProProvider::DATAFORSEO, $request,
            fn (SeoProProvider $account, array $hosts): Measured|QueuedTask => $kind === 'rank_queued'
                ? $this->providers->searchData($account)->queueRank($keyword, $device)
                : $this->providers->searchData($account)->rank($keyword, $device, $hosts),
            hosts: fn (): array => $this->ownHosts($site), pool: $request['speed'] === 'live' ? SeoProLedger::LIVE : SeoProLedger::GENERAL);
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
     * The most a month of this many credits can cost: each pool spent on the dearest measurement it
     * pays for and that is open now, or the daily share of the site used up every day, whichever is less.
     */
    public static function worstMonthMicros(?int $credits, ?int $live = 0): int
    {
        $settings = SeoProSetting::current();
        $days = 31 * $settings->siteCapMicros();
        $dearest = [SeoProLedger::GENERAL => 0, SeoProLedger::LIVE => 0];
        foreach (self::openMeasurements($settings->spends()) as [$kind, $account, $rows, $pools]) {
            $price = (int) config('seo_pro.credits.'.$kind);
            if ($price > 0) {
                foreach ($pools as $pool) {
                    $dearest[$pool] = max($dearest[$pool], self::estimate($kind, $account, $rows) / $price);
                }
            }
        }

        $worst = 0;
        foreach ([SeoProLedger::GENERAL => $credits, SeoProLedger::LIVE => $live] as $pool => $count) {
            // Unlimited: only the daily share stops it, unless nothing is open for this pool.
            $worst += $count === null ? ($dearest[$pool] > 0 ? $days : 0) : $count * $dearest[$pool];
        }

        return (int) min($days, ceil($worst));
    }

    /** @return list<array{string, SeoProProvider, int, list<'general'|'live'>}> paid measurement, its account, the most rows it can ask for, the pools it is paid from */
    private static function openMeasurements(bool $spends): array
    {
        $accounts = SeoProProvider::everyone();
        $data = $accounts[SeoProProvider::DATAFORSEO];
        $general = [SeoProLedger::GENERAL];
        $all = [['rank', $data, 0, [SeoProLedger::GENERAL, SeoProLedger::LIVE]], ['rank_queued', $data, 0, $general], ['map_point', $data, 0, $general],
            ['keywords', $data, SeoProInput::MAX_KEYWORDS, $general], ['backlinks', $data, SeoProInput::MAX_BACKLINKS, $general]];
        foreach (SeoProProvider::ENGINES as $engine) {
            $all[] = ['ai_answer', $accounts[$engine], 0, $general];
        }

        return array_values(array_filter($all, static fn (array $row): bool => $spends && $row[1]->isReady()));
    }

    /**
     * Same order for every measurement: a stored answer first, then everything that costs nothing to
     * check, then the reservation, and only then the provider.
     *
     * @param  array{request_id: string, params: array<string, mixed>}  $request
     * @param  Closure(SeoProProvider, list<string>): (Measured|QueuedTask)  $call
     * @param  (Closure(): list<string>)|null  $hosts  the site's own hosts, when the measurement is about them
     * @param  'general'|'live'  $pool
     * @return array<string, mixed>
     *
     * @throws SeoProException
     */
    private function measure(Site $site, string $kind, string $provider, array $request, Closure $call, ?Closure $hosts = null, int $rows = 0, string $pool = SeoProLedger::GENERAL): array
    {
        $hash = hash('sha256', $kind.'|'.json_encode($request['params'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $known = $this->ledger->known($site, $request['request_id'], $hash);
        if ($known !== null) {
            return $this->answered($site, $known, $known->state === SeoProCall::QUEUED ? $this->waiting($site, $known) : $known->answer ?? []);
        }

        $account = SeoProProvider::named($provider);
        if (! self::isOpen($account, SeoProSetting::current()->spends())) {
            throw SeoProException::notConfigured();
        }
        $own = $hosts === null ? [] : $hosts();

        $slots = $this->slots($site);
        try {
            $reserved = $this->ledger->reserve($site, $request['request_id'], $hash, $kind, $provider,
                max(0, (int) config('seo_pro.credits.'.$kind)), $this->limit($site, $pool), self::estimate($kind, $account, $rows), $pool);

            return $this->answered($site, $reserved, match ($reserved->state) {
                // The same request was answered or got into the queue while this one was on its way.
                SeoProCall::SETTLED => $reserved->answer ?? [],
                SeoProCall::QUEUED => self::queued($reserved),
                default => $this->run($reserved, $account, $call, $own),
            });
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    /**
     * A measurement in the provider's queue: its result when it is there. Nothing is charged here.
     * Trouble on the way (no connection, a refused key, no free place) leaves it waiting, because
     * the task is paid; only a failed task, or a result that is still missing at the end of the time,
     * gives the credits back. The ledger gives up what cannot be asked for after a day.
     *
     * @return array<string, mixed>
     *
     * @throws SeoProException
     */
    private function waiting(Site $site, SeoProCall $call): array
    {
        $account = SeoProProvider::named($call->provider);
        // Not released on purpose: it also spaces the questions out.
        if (! $account->hasSecret() || ! Cache::lock('seo-pro:task:'.$call->id, self::ASK_SECONDS)->get()) {
            return self::queued($call);
        }
        try {
            $slots = $this->slots($site);
        } catch (SeoProException) {
            return self::queued($call);
        }

        try {
            $measured = $this->providers->searchData($account)->queuedRank((string) $call->task_id, array_values($call->answer['hosts'] ?? []));
            if ($measured === null) {
                if ($call->running_until?->isFuture() === true) {
                    return self::queued($call);
                }
                $this->ledger->release($call, null);

                throw SeoProException::provider('Kuyruktaki ölçüm zamanında tamamlanmadı, hakkınız geri verildi. Yeniden deneyebilirsiniz.');
            }
            if (self::quotes($measured->data, $account)) {
                throw new ProviderException('invalid_response', final: true);
            }
        } catch (ProviderException $exception) {
            // Fetching is free, so it says nothing about the balance.
            if (! $account->isOutOfMoney()) {
                $account->recordError($exception->error);
            }
            if (! $exception->final) {
                return self::queued($call);
            }
            $this->ledger->release($call, null);

            throw SeoProException::provider();
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
        if (! $account->isOutOfMoney()) {
            $account->recordSuccess();
        }
        // Given up in the same moment: the credits are back, so there is no answer either.
        if (! $this->ledger->settle($call, $measured->data, null)) {
            throw SeoProException::provider();
        }

        return $measured->data;
    }

    /**
     * Half the time it has waited so far, 2 to 15 minutes: the standard queue takes about 5 on
     * average and up to 45, and a whole weekly run asks for its tasks one by one.
     *
     * @return array{state: 'queued', retry_after: int}
     */
    private static function queued(SeoProCall $call): array
    {
        $waited = max(0, now()->getTimestamp() - ($call->created_at?->getTimestamp() ?? 0));

        return ['state' => 'queued', 'retry_after' => min(900, max(120, intdiv($waited, 2)))];
    }

    /**
     * @param  Closure(SeoProProvider, list<string>): (Measured|QueuedTask)  $call
     * @param  list<string>  $hosts
     * @return array<string, mixed>
     *
     * @throws SeoProException
     */
    private function run(SeoProCall $reserved, SeoProProvider $account, Closure $call, array $hosts): array
    {
        try {
            $measured = $call($account, $hosts);
            if ($measured instanceof QueuedTask) {
                if (! $this->ledger->queue($reserved, $measured, $hosts)) {
                    throw new ProviderException('timeout', $measured->costUsd);
                }
                $account->recordSuccess();

                return self::queued($reserved);
            }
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
     * With the credits of the pool the call was paid from, whatever the request says now.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function answered(Site $site, SeoProCall $call, array $data): array
    {
        return $data + ['credits' => $this->credits($site, $call->pool)]
            + (in_array($call->kind, ['rank', 'rank_queued'], true) ? ['pool' => $call->pool] : []);
    }

    /** @return array{limit: int|null, used: int} */
    private function credits(Site $site, string $pool = SeoProLedger::GENERAL): array
    {
        return ['limit' => $this->limit($site, $pool), 'used' => $this->ledger->used($site, $pool)];
    }

    private function limit(Site $site, string $pool): ?int
    {
        return self::limits(SiteEntitlements::forSite($site)->moduleLimits ?? [])[$pool];
    }

    /**
     * Credits a month of both pools; what the module limits do not name is 0. null = unlimited.
     *
     * @param  array<string, array<string, int|null>>  $moduleLimits
     * @return array{general: int|null, live: int|null}
     */
    public static function limits(array $moduleLimits): array
    {
        $limits = $moduleLimits[self::MODULE] ?? [];
        $of = static fn (string $pool): ?int => array_key_exists(self::POOLS[$pool], $limits) ? $limits[self::POOLS[$pool]] : 0;

        return ['general' => $of(SeoProLedger::GENERAL), 'live' => $of(SeoProLedger::LIVE)];
    }

    private static function isOpen(SeoProProvider $account, bool $spends): bool
    {
        return $account->isReady() && ! $account->isOutOfMoney() && ($spends || ! $account->isPaid());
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
