<?php

namespace App\Services\SiteAssistant\Worker;

use App\Models\Site;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Money and places of the worker (docs/modules/site-assistant.md). The worst case of a call is booked before
 * it is made and replaced by the real cost after it. The settings row is the one lock: whoever holds it sees
 * every booking made before, so no limit can be passed by workers at the same time. No outside call is made
 * while it is held. A run that dies keeps what it had booked.
 */
final class AssistantLedger
{
    /** Runs at the same time, measuring included. One per site. */
    public const MAX_RUNNING = 2;

    /** Longer than a run can take (RunSiteAssistantJob::$timeout); after this it has died. */
    public const RUN_SECONDS = 960;

    /** Which limit stands in the way of a call. */
    public const LIMIT_MONTH = 'limit_month';

    public const LIMIT_SITE = 'limit_site';

    public const LIMIT_REQUEST = 'limit_request';

    public const LIMITS = [self::LIMIT_MONTH, self::LIMIT_SITE, self::LIMIT_REQUEST];

    /** Hand-overs of a site per day because of a limit; the site allows 40 claims a day, work included. */
    private const HAND_OVERS_PER_DAY = 20;

    /** The run began in another month; its row belongs to that one. */
    public const MONTH_OVER = 'month_over';

    /** What the first call of a run books: the tools and instructions of a site, counted a byte a token. */
    private const FIRST_PROMPT_TOKENS = 80_000;

    /**
     * Which limit leaves no room for even the first call, by money that is really gone. Asked before a request
     * is claimed: with a full limit it is only claimed to be handed over (AssistantWorker::handOver()).
     */
    public function full(Site $site, string $model, ?string $request = null): ?string
    {
        return $this->limit(SiteAssistantSetting::current(), (string) $site->id, $request, self::firstMicros($model), settled: true);
    }

    /** No room for the first call right now, open bookings of other runs included: wait, most of it comes back. */
    public function crowded(Site $site, string $model, string $request): bool
    {
        return $this->limit(SiteAssistantSetting::current(), (string) $site->id, $request, self::firstMicros($model)) !== null;
    }

    /** The same question as full() for the next call of a run that reserve() refused. */
    public function fullFor(SiteAssistantRun $run, int $micros): ?string
    {
        return $this->limit(SiteAssistantSetting::current(), $run->site_id, $run->request, $micros, settled: true);
    }

    /** What the first call of a run books; a limit below it would let no request be worked on. */
    public static function firstMicros(string $model): int
    {
        return AssistantModels::worstMicros($model, self::FIRST_PROMPT_TOKENS, AssistantWorker::MAX_TOKENS);
    }

    /**
     * May this request be claimed only to hand it over? Not when that was tried within a day without success (it
     * is left alone, the team was told), and not when the site had its share of such claims.
     */
    public function mayHandOver(Site $site, string $request): bool
    {
        $today = SiteAssistantRun::query()->where('site_id', $site->id)->where('started_at', '>', now()->subDay())->whereIn('reason', self::LIMITS);

        return (clone $today)->where('model_calls', 0)->count() < self::HAND_OVERS_PER_DAY
            && ! $today->where('request', $request)->where('result', '!=', SiteAssistantRun::HANDED_OVER)->exists();
    }

    /** Null: no free place, or the site already has a run. */
    public function start(Site $site, string $request, string $model, string $source): ?SiteAssistantRun
    {
        return $this->locked(function (?SiteAssistantSetting $settings) use ($site, $request, $model, $source): ?SiteAssistantRun {
            SiteAssistantRun::query()->where('state', SiteAssistantRun::RUNNING)->where('running_until', '<=', now())
                ->update(['state' => SiteAssistantRun::DONE, 'result' => SiteAssistantRun::DIED, 'finished_at' => DB::raw('running_until')]);
            $running = SiteAssistantRun::query()->where('state', SiteAssistantRun::RUNNING)->pluck('site_id');
            if ($settings === null || $running->count() >= self::MAX_RUNNING || $running->contains((string) $site->id)) {
                return null;
            }

            return SiteAssistantRun::query()->create([
                'site_id' => $site->id,
                'request' => $request,
                'source' => $source,
                'model' => $model,
                'instructions' => AssistantInstructions::VERSION,
                'state' => SiteAssistantRun::RUNNING,
                'month' => self::month(),
                'running_until' => now()->addSeconds(self::RUN_SECONDS),
                'started_at' => now(),
            ])->refresh();
        });
    }

    /** Books the worst case of the next call. A string names the limit that does not allow it. */
    public function reserve(SiteAssistantRun $run, int $worstMicros): ?string
    {
        return $this->locked(function (?SiteAssistantSetting $settings) use ($run, $worstMicros): ?string {
            if ($settings === null) {
                return self::LIMIT_MONTH;
            }
            if ($run->month !== self::month()) {
                return self::MONTH_OVER;
            }
            $limit = $this->limit($settings, $run->site_id, $run->request, $worstMicros);
            if ($limit === null) {
                SiteAssistantRun::query()->whereKey($run->id)->increment('reserved_micros', $worstMicros, ['model_calls' => DB::raw('model_calls + 1')]);
                $run->refresh();
            }

            return $limit;
        });
    }

    /** The provider said what the call used. */
    public function settle(SiteAssistantRun $run, int $worstMicros, ModelUsage $usage): void
    {
        $this->close($run, $worstMicros, AssistantModels::costMicros($run->model, $usage), $usage);
    }

    /** Nothing was charged. */
    public function release(SiteAssistantRun $run, int $worstMicros): void
    {
        $this->close($run, $worstMicros, 0);
    }

    /** Nobody knows whether it was charged: the worst case counts as spent. */
    public function keep(SiteAssistantRun $run, int $worstMicros): void
    {
        $this->close($run, $worstMicros, $worstMicros);
    }

    public function countTool(SiteAssistantRun $run): void
    {
        SiteAssistantRun::query()->whereKey($run->id)->increment('tool_calls');
    }

    public function finish(SiteAssistantRun $run, string $result, ?string $reason): void
    {
        SiteAssistantRun::query()->whereKey($run->id)->where('state', SiteAssistantRun::RUNNING)
            ->update(['state' => SiteAssistantRun::DONE, 'result' => $result, 'reason' => $reason, 'running_until' => null, 'finished_at' => now()]);
        $run->refresh();
    }

    /** This month, open bookings included; of one site or of all. */
    public function spentMicros(?string $siteId = null, bool $settled = false): int
    {
        return self::sum(SiteAssistantRun::query()->where('month', self::month())->when($siteId !== null, static fn ($query) => $query->where('site_id', $siteId)), $settled);
    }

    public static function month(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m');
    }

    /** The limit that `$micros` more would pass. `settled`: without what running calls have booked for the moment. */
    private function limit(SiteAssistantSetting $settings, string $siteId, ?string $request, int $micros, bool $settled = false): ?string
    {
        return match (true) {
            $this->spentMicros(settled: $settled) + $micros > $settings->monthlyCapMicros() => self::LIMIT_MONTH,
            $this->spentMicros($siteId, $settled) + $micros > $settings->siteCapMicros() => self::LIMIT_SITE,
            $request !== null && $this->spentOnRequest($siteId, $request, $settled) + $micros > $settings->requestCapMicros() => self::LIMIT_REQUEST,
            default => null,
        };
    }

    /** All runs of the request, whenever they were: tries after an error and after an answer count together. */
    private function spentOnRequest(string $siteId, string $request, bool $settled): int
    {
        return self::sum(SiteAssistantRun::query()->where('site_id', $siteId)->where('request', $request), $settled);
    }

    private function close(SiteAssistantRun $run, int $worstMicros, int $costMicros, ?ModelUsage $usage = null): void
    {
        SiteAssistantRun::query()->whereKey($run->id)->toBase()->update([
            'reserved_micros' => DB::raw('reserved_micros - '.$worstMicros),
            'cost_micros' => DB::raw('cost_micros + '.$costMicros),
            ...($usage === null ? [] : [
                'input_tokens' => DB::raw('input_tokens + '.$usage->input),
                'cache_write_tokens' => DB::raw('cache_write_tokens + '.$usage->cacheWrite),
                'cache_read_tokens' => DB::raw('cache_read_tokens + '.$usage->cacheRead),
                'output_tokens' => DB::raw('output_tokens + '.$usage->output),
            ]),
        ]);
        $run->refresh();
    }

    /** @param  Builder<SiteAssistantRun>  $query */
    private static function sum($query, bool $settled): int
    {
        // The booking of a run that died never comes back, so it is gone for good.
        return (int) ($settled
            ? $query->toBase()->selectRaw('coalesce(sum(cost_micros + case when state = ? and running_until > ? then 0 else reserved_micros end), 0) as micros', [SiteAssistantRun::RUNNING, now()])
            : $query->toBase()->selectRaw('coalesce(sum(cost_micros + reserved_micros), 0) as micros'))->value('micros');
    }

    /**
     * @template T
     *
     * @param  callable(?SiteAssistantSetting): T  $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        // The lock is the first statement on purpose: MySQL takes its snapshot at the first plain read, which
        // must come after it.
        return DB::transaction(static fn (): mixed => $work(SiteAssistantSetting::query()->whereKey(1)->lockForUpdate()->first()), 3);
    }
}
