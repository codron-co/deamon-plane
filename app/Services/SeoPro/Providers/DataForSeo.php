<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;
use App\Services\SeoPro\QueuedTask;

/** DataForSEO API v3, one task per call; live, and the standard queue for ranks. Sources: docs/modules/seo-pro.md. */
final class DataForSeo implements ProviderCheck, SearchData
{
    private const API = 'https://api.dataforseo.com/v3/';

    /** "Turkiye" in DataForSEO's own list, so the code and never the name. */
    private const TURKEY = 2792;

    private const LANGUAGE = 'tr';

    private const OK = 20000;

    private const NO_RESULTS = 40102;

    /** The missing pages are not charged; the rest is there. */
    private const PARTIAL = 40106;

    private const TASK_CREATED = 20100;

    /** "Task handed" and "task in queue". */
    private const PENDING = [40601, 40602];

    private const DEPTH = 100;

    private const QUEUE_TIMEOUT = 20;

    public function __construct(private readonly SeoProProvider $account) {}

    public function check(): void
    {
        $answer = $this->call('appendix/user_data', null, ProviderHttp::CHECK_TIMEOUT);
        $balance = $answer['result']['money']['balance'] ?? null;
        if ((is_int($balance) || is_float($balance)) && $balance <= 0) {
            throw new ProviderException('no_balance');
        }
    }

    public function keywords(array $seeds, int $limit): Measured
    {
        $answer = $this->call('dataforseo_labs/google/keyword_ideas/live', [
            'keywords' => $seeds,
            'location_code' => self::TURKEY,
            'language_code' => self::LANGUAGE,
            'limit' => $limit,
        ]);

        $rows = [];
        foreach (array_slice(Clean::rows($answer['result']['items'] ?? null), 0, $limit) as $item) {
            $keyword = Clean::text($item['keyword'] ?? null, 200);
            if ($keyword === null) {
                continue;
            }
            $info = is_array($item['keyword_info'] ?? null) ? $item['keyword_info'] : [];
            $level = is_string($info['competition_level'] ?? null) ? strtolower($info['competition_level']) : null;
            $rows[] = [
                'keyword' => $keyword,
                'volume' => Clean::whole($info['search_volume'] ?? null),
                'cpc' => Clean::number($info['cpc'] ?? null, 100_000),
                'competition' => in_array($level, ['low', 'medium', 'high'], true) ? $level : null,
                'trend' => self::trend($info['monthly_searches'] ?? null),
            ];
        }

        return new Measured(['rows' => $rows], $answer['cost']);
    }

    public function rank(string $keyword, string $device, array $hosts): Measured
    {
        $answer = $this->call('serp/google/organic/live/advanced', self::rankTask($keyword, $device));

        return new Measured(self::rankOf($answer['result'], $hosts), $answer['cost']);
    }

    public function queueRank(string $keyword, string $device): QueuedTask
    {
        // Priority 1 is the standard queue, the cheapest one.
        $answer = $this->call('serp/google/organic/task_post', self::rankTask($keyword, $device) + ['priority' => 1], self::QUEUE_TIMEOUT, [self::TASK_CREATED]);
        if ($answer['code'] !== self::TASK_CREATED || $answer['id'] === null) {
            throw new ProviderException('invalid_response', $answer['cost']);
        }

        return new QueuedTask($answer['id'], $answer['cost']);
    }

    public function queuedRank(string $taskId, array $hosts): ?Measured
    {
        $answer = $this->call('serp/google/organic/task_get/advanced/'.rawurlencode($taskId), null, self::QUEUE_TIMEOUT, self::PENDING);

        // Its `cost` repeats the price of the post; fetching is free.
        return in_array($answer['code'], self::PENDING, true) ? null : new Measured(self::rankOf($answer['result'], $hosts), null);
    }

    /** @return array<string, mixed> the same for both speeds */
    private static function rankTask(string $keyword, string $device): array
    {
        return [
            'keyword' => self::escaped($keyword),
            'location_code' => self::TURKEY,
            'language_code' => self::LANGUAGE,
            'device' => $device,
            'os' => $device === 'mobile' ? 'android' : 'windows',
            'depth' => self::DEPTH,
        ];
    }

    /**
     * @param  array<mixed>  $result
     * @param  list<string>  $hosts
     * @return array<string, mixed>
     */
    private static function rankOf(array $result, array $hosts): array
    {
        $own = null;
        $top = [];
        foreach (self::ranked($result['items'] ?? null, 'organic', self::DEPTH) as [$position, $item]) {
            $url = Clean::url($item['url'] ?? null);
            if ($url === null) {
                continue;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $title = Clean::text($item['title'] ?? null, 300);
            if ($own === null && self::isOneOf($url, $hosts)) {
                $own = ['position' => $position, 'url' => $url, 'title' => $title];
            }
            if (count($top) < 10) {
                $top[] = ['position' => $position, 'domain' => $host, 'url' => $url, 'title' => $title ?? $host];
            }
        }

        $types = is_array($result['item_types'] ?? null) ? $result['item_types'] : [];
        $features = array_filter($types, static fn (mixed $type): bool => is_string($type) && $type !== 'organic' && preg_match('/\A[a-z0-9_]{1,40}\z/', $type) === 1);

        return [
            ...($own ?? ['position' => null, 'url' => null, 'title' => null]),
            'top' => $top,
            'features' => array_slice(array_values(array_unique($features)), 0, 30),
            'checked_at' => Clean::now(),
        ];
    }

    public function mapPoint(string $keyword, float $lat, float $lng, int $zoom, ?string $placeId, ?string $name): Measured
    {
        // Up to 100 results cost the same as 20, so a business further down still gets its place.
        $answer = $this->call('serp/google/maps/live/advanced', [
            'keyword' => self::escaped($keyword),
            'location_coordinate' => sprintf('%.6F,%.6F,%dz', $lat, $lng, $zoom),
            'language_code' => self::LANGUAGE,
            'device' => 'desktop',
            'os' => 'windows',
            'depth' => self::DEPTH,
            // Google may otherwise jump to another place than the asked point.
            'search_places' => false,
        ]);

        $position = null;
        $top = [];
        foreach (self::ranked($answer['result']['items'] ?? null, 'maps_search', self::DEPTH) as [$rank, $item]) {
            $title = Clean::text($item['title'] ?? null, 200);
            if ($title === null) {
                continue;
            }
            $id = is_string($item['place_id'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{5,255}\z/', $item['place_id']) === 1 ? $item['place_id'] : null;
            // The name only counts without an id: branches of a chain share it.
            $own = $placeId !== null ? $id === $placeId : self::folded($title) === self::folded((string) $name);
            if ($own) {
                $position ??= $rank;
            }
            if (count($top) < 20) {
                $rating = is_array($item['rating'] ?? null) ? $item['rating'] : [];
                $top[] = [
                    'position' => $rank,
                    'name' => $title,
                    'place_id' => $id,
                    'rating' => Clean::number($rating['value'] ?? null, 5),
                    'reviews' => Clean::whole($rating['votes_count'] ?? null),
                    'domain' => Clean::domain($item['domain'] ?? null),
                ];
            }
        }

        return new Measured(['position' => $position, 'top' => $top, 'checked_at' => Clean::now()], $answer['cost']);
    }

    public function backlinks(string $host, int $limit): Measured
    {
        // Subdomains included: without them links to the www address would be missing.
        $target = ['target' => $host, 'include_subdomains' => true, 'rank_scale' => 'one_hundred'];
        $summary = $this->call('backlinks/summary/live', $target + ['backlinks_status_type' => 'live'], 30);
        try {
            $list = $this->call('backlinks/backlinks/live', $target + [
                'mode' => 'one_per_domain',
                'backlinks_status_type' => 'all',
                'order_by' => ['rank,desc'],
                'limit' => $limit,
            ], 40);
        } catch (ProviderException $exception) {
            // The first call is paid already.
            throw new ProviderException($exception->error, self::sum($summary['cost'], $exception->costUsd));
        }

        // Counted before cleaning. A list shorter than asked for is complete whatever total_count
        // says: the docs do not tell whether that counts domains or all links in this mode.
        $raw = is_array($list['result']['items'] ?? null) ? count($list['result']['items']) : 0;
        $total = Clean::whole($list['result']['total_count'] ?? null);
        $more = $list['partial'] || ($raw >= $limit && ($total === null || $total > $limit)) || $raw > $limit;

        $rows = [];
        foreach (array_slice(Clean::rows($list['result']['items'] ?? null), 0, $limit) as $item) {
            $from = Clean::url($item['url_from'] ?? null);
            $to = Clean::url($item['url_to'] ?? null);
            $toHost = strtolower((string) parse_url((string) $to, PHP_URL_HOST));
            if ($from === null || $to === null || ($toHost !== $host && ! str_ends_with($toHost, '.'.$host))) {
                continue;
            }
            $rows[] = [
                'domain' => Clean::domain($item['domain_from'] ?? null) ?? strtolower((string) parse_url($from, PHP_URL_HOST)),
                'url_from' => $from,
                'url_to' => $to,
                'anchor' => Clean::text($item['anchor'] ?? null, 300),
                'dofollow' => ($item['dofollow'] ?? null) === true,
                'first_seen' => Clean::day($item['first_seen'] ?? null),
                'lost' => ($item['is_lost'] ?? null) === true,
            ];
        }

        return new Measured([
            'summary' => [
                'backlinks' => Clean::whole($summary['result']['backlinks'] ?? null) ?? 0,
                'referring_domains' => Clean::whole($summary['result']['referring_domains'] ?? null) ?? 0,
                'rank' => Clean::whole($summary['result']['rank'] ?? null, 100),
                'broken' => Clean::whole($summary['result']['broken_backlinks'] ?? null),
            ],
            'rows' => $rows,
            'truncated' => $more || count($rows) < $raw,
        ], self::sum($summary['cost'], $list['cost']));
    }

    /**
     * @param  array<string, mixed>|null  $task  null sends a GET
     * @param  list<int>  $also  codes that are fine for this address as well
     * @return array{result: array<mixed>, cost: float|null, partial: bool, code: int, id: string|null}
     *
     * @throws ProviderException
     */
    private function call(string $path, ?array $task, int $timeout = ProviderHttp::TIMEOUT, array $also = []): array
    {
        $answer = ProviderHttp::send(self::API.$path, [
            'Authorization' => 'Basic '.base64_encode($this->account->login.':'.$this->account->secret),
        ], $task === null ? null : [$task], $timeout);

        $cost = Clean::number($answer['cost'] ?? null, 1000);
        $first = Clean::rows($answer['tasks'] ?? null)[0] ?? [];
        // Errors come with HTTP 200 too, on the call or on its task.
        $code = self::OK;
        foreach ([$answer['status_code'] ?? null, $first['status_code'] ?? null] as $code) {
            // The answer about a waiting task may carry no task at all.
            if (in_array($code, $also, true)) {
                break;
            }
            if (! in_array($code, [self::OK, self::NO_RESULTS, self::PARTIAL], true)) {
                $problem = self::problem($code);

                // 4xxxx that is not about the account is about the task; 5xxxx is DataForSEO itself.
                throw new ProviderException($problem, $cost, final: str_starts_with($problem, 'dataforseo_4'));
            }
        }
        $id = $first['id'] ?? null;

        return [
            'code' => $code,
            'id' => is_string($id) && preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $id) === 1 ? $id : null,
            'result' => Clean::rows($first['result'] ?? null)[0] ?? [],
            'cost' => $cost,
            'partial' => ($first['status_code'] ?? null) === self::PARTIAL,
        ];
    }

    private static function problem(mixed $code): string
    {
        return match (true) {
            ! is_int($code) => 'invalid_response',
            in_array($code, [40100, 40104], true) => 'key_refused',
            in_array($code, [40200, 40210], true) => 'no_balance',
            in_array($code, [40204, 40207], true) => 'no_permission',
            in_array($code, [40202, 40203, 40209], true) => 'quota',
            default => 'dataforseo_'.$code,
        };
    }

    private static function sum(?float $first, ?float $second): ?float
    {
        return $first === null || $second === null ? null : $first + $second;
    }

    /** @param  list<string>  $hosts */
    private static function isOneOf(string $url, array $hosts): bool
    {
        return in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $hosts, true);
    }

    /**
     * Items of one type with their place among themselves, best first.
     *
     * @return list<array{int, array<mixed>}>
     */
    private static function ranked(mixed $items, string $type, int $max): array
    {
        $ranked = [];
        foreach (Clean::rows($items) as $item) {
            $rank = Clean::whole($item['rank_group'] ?? null);
            if (($item['type'] ?? null) === $type && $rank !== null && $rank >= 1 && $rank <= $max) {
                $ranked[] = [$rank, $item];
            }
        }
        usort($ranked, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranked;
    }

    /** @return list<array{month: string, volume: int}> oldest first, at most two years */
    private static function trend(mixed $months): array
    {
        $trend = [];
        foreach (Clean::rows($months) as $row) {
            $year = Clean::whole($row['year'] ?? null);
            $month = Clean::whole($row['month'] ?? null);
            $volume = Clean::whole($row['search_volume'] ?? null);
            if ($year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12 && $volume !== null) {
                $name = sprintf('%04d-%02d', $year, $month);
                $trend[$name] = ['month' => $name, 'volume' => $volume];
            }
        }
        ksort($trend);

        return array_values(array_slice($trend, -24));
    }

    /** DataForSEO decodes the keyword of a SERP task once more. */
    private static function escaped(string $keyword): string
    {
        return strtr($keyword, ['%' => '%25', '+' => '%2B']);
    }

    /** Turkish case folding; only letters and digits count. */
    private static function folded(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(strtr($name, ['I' => 'ı', 'İ' => 'i'])));
    }
}
