<?php

namespace App\Services\SeoPro;

use App\Models\SeoProCall;
use App\Models\SeoProSetting;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Credits of the sites and money of Plane (docs/modules/seo-pro.md). Both are reserved before a
 * provider is called and corrected afterwards. The settings row is the one lock: whoever holds it
 * sees every reservation made before, so no limit can be passed by calls at the same time.
 * The provider is never called while it is held.
 */
final class SeoProLedger
{
    /** Longer than a call can take (nginx and PHP stop at 120 seconds); after this it has died. */
    public const RUN_SECONDS = 150;

    /** A queued task that is not ready by then gives its credits back, once the provider was asked a last time. */
    public const QUEUE_HOURS = 6;

    public const GENERAL = 'general';

    /** Live rank measurements only; neither pool stands in for the other. */
    public const LIVE = 'live';

    /** Answers and request ids live this long, and so does a queued task whose result cannot be fetched. */
    public const KEEP_HOURS = 24;

    public const KEEP_MONTHS = 13;

    private const ZONE = 'Europe/Istanbul';

    /**
     * The call this request id already has, answered or waiting in the provider's queue; null when it may run.
     *
     * @throws SeoProException
     */
    public function known(Site $site, string $requestId, string $hash): ?SeoProCall
    {
        $call = $this->find($site, $requestId);
        if ($call === null) {
            return null;
        }
        if (! hash_equals($call->body_hash, $hash)) {
            throw SeoProException::validation('Bu istek kimliği başka bir istek için kullanıldı.');
        }
        if (in_array($call->state, [SeoProCall::SETTLED, SeoProCall::QUEUED], true)) {
            return $call;
        }
        if ($call->state === SeoProCall::RESERVED && $call->running_until?->isFuture()) {
            throw SeoProException::rateLimited('Bu ölçüm hâlâ sürüyor. Biraz sonra yeniden deneyin.', 15);
        }

        return null;
    }

    /**
     * Takes the credits and the estimated money, or refuses. A call that is not reserved is the
     * same request, answered or queued in the meantime.
     *
     * @throws SeoProException
     */
    public function reserve(Site $site, string $requestId, string $hash, string $kind, string $provider, int $credits, ?int $limit, int $estimateMicros, string $pool = self::GENERAL): SeoProCall
    {
        return DB::transaction(function () use ($site, $requestId, $hash, $kind, $provider, $credits, $limit, $estimateMicros, $pool): SeoProCall {
            // First statement on purpose: MySQL takes its snapshot at the first plain read, which
            // must come after the lock.
            $settings = SeoProSetting::query()->whereKey(1)->lockForUpdate()->first() ?? throw SeoProException::notConfigured();

            $known = $this->known($site, $requestId, $hash);
            if ($known !== null) {
                return $known;
            }
            // Failed, died or too old: the row stays for the books, the id is free again.
            SeoProCall::query()->where('site_id', $site->id)->where('request_id', $requestId)->whereIn('state', [SeoProCall::RESERVED, SeoProCall::QUEUED])
                ->update(['state' => SeoProCall::RELEASED, 'running_until' => null]);
            SeoProCall::query()->where('site_id', $site->id)->where('request_id', $requestId)->update(['request_id' => null, 'answer' => null]);

            // Without any credits in the pool there is nothing, the free measurements included.
            if ($limit !== null && ($limit === 0 || ($credits > 0 && $this->used($site, $pool) + $credits > $limit))) {
                throw SeoProException::creditsExhausted();
            }
            if ($estimateMicros > 0 && ($this->spentToday($site) + $estimateMicros > $settings->siteCapMicros()
                || $this->spentToday() + $estimateMicros > $settings->capMicros())) {
                throw SeoProException::budgetReached();
            }

            $now = self::now();

            return SeoProCall::query()->create([
                'site_id' => $site->id,
                'request_id' => $requestId,
                'body_hash' => $hash,
                'kind' => $kind,
                'provider' => $provider,
                'state' => SeoProCall::RESERVED,
                'credits' => $credits,
                'pool' => $pool,
                'cost_micros' => $estimateMicros,
                'month' => $now->format('Y-m'),
                'day' => $now->format('Y-m-d'),
                'running_until' => now()->addSeconds(self::RUN_SECONDS),
            ]);
        }, 3);
    }

    /**
     * The provider took the task: from now on the row waits, and so do its credits and its money.
     * The proven hosts wait in the place of the answer.
     *
     * @param  list<string>  $hosts
     */
    public function queue(SeoProCall $call, QueuedTask $task, array $hosts): bool
    {
        return SeoProCall::query()->whereKey($call->id)->where('state', SeoProCall::RESERVED)->update([
            'state' => SeoProCall::QUEUED,
            'task_id' => $task->id,
            'answer' => json_encode(['hosts' => $hosts], JSON_THROW_ON_ERROR),
            'running_until' => now()->addHours(self::QUEUE_HOURS),
        ] + self::cost($task->costUsd)) === 1;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return bool false when the call was already closed
     */
    public function settle(SeoProCall $call, array $answer, ?float $costUsd): bool
    {
        return $this->close($call, ['state' => SeoProCall::SETTLED, 'answer' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)], $costUsd);
    }

    /** Gives the credits back. Money the provider took, or may have taken, stays counted. */
    public function release(SeoProCall $call, ?float $costUsd): void
    {
        $this->close($call, ['state' => SeoProCall::RELEASED, 'answer' => null], $costUsd);
    }

    /** Credits of one pool in this calendar month, running and queued calls included; one that died does not count. */
    public function used(Site $site, string $pool = self::GENERAL): int
    {
        return (int) SeoProCall::query()->where('site_id', $site->id)->where('month', self::now()->format('Y-m'))->where('pool', $pool)
            ->where(fn ($query) => $query->whereIn('state', [SeoProCall::SETTLED, SeoProCall::QUEUED])
                ->orWhere(fn ($running) => $running->where('state', SeoProCall::RESERVED)->where('running_until', '>', now())))
            ->sum('credits');
    }

    /** Of one site or of all. Failed and died calls count as well: the provider may have charged them. */
    public function spentToday(?Site $site = null): int
    {
        return (int) SeoProCall::query()->where('day', self::now()->format('Y-m-d'))
            ->when($site !== null, fn ($query) => $query->where('site_id', $site?->id))->sum('cost_micros');
    }

    public function resetsAt(): string
    {
        return self::now()->startOfMonth()->addMonth()->toIso8601String();
    }

    /**
     * Calls, credits and money per site in this month, the most expensive first.
     *
     * @return list<array{site: Site|null, calls: int, failed: int, credits: int, live_credits: int, cost_micros: int}>
     */
    public function month(): array
    {
        $rows = SeoProCall::query()->where('month', self::now()->format('Y-m'))
            ->selectRaw('site_id, count(*) as calls, sum(case when state = ? then 1 else 0 end) as failed, sum(case when state in (?, ?) and pool = ? then credits else 0 end) as used, sum(case when state in (?, ?) and pool = ? then credits else 0 end) as live, sum(cost_micros) as micros', [
                SeoProCall::RELEASED, SeoProCall::SETTLED, SeoProCall::QUEUED, self::GENERAL, SeoProCall::SETTLED, SeoProCall::QUEUED, self::LIVE,
            ])
            ->groupBy('site_id')->orderByDesc('micros')->orderByDesc('calls')->toBase()->get();
        $sites = Site::withTrashed()->with('agreement')->whereKey($rows->pluck('site_id')->all())->get()->keyBy('id');

        return $rows->map(static fn (object $row): array => [
            'site' => $sites->get($row->site_id),
            'calls' => (int) $row->calls,
            'failed' => (int) $row->failed,
            'credits' => (int) $row->used,
            'live_credits' => (int) $row->live,
            'cost_micros' => (int) $row->micros,
        ])->values()->all();
    }

    /** Gives up queued tasks and drops stored answers after a day, and the rows after 13 months. */
    public function prune(): void
    {
        SeoProCall::query()->where('state', SeoProCall::QUEUED)->where('created_at', '<', now()->subHours(self::KEEP_HOURS))
            ->update(['state' => SeoProCall::RELEASED, 'running_until' => null, 'answer' => null]);
        SeoProCall::query()->where('created_at', '<', now()->subHours(self::KEEP_HOURS))
            ->where(fn ($query) => $query->whereNotNull('answer')->orWhereNotNull('request_id'))
            ->update(['answer' => null, 'request_id' => null]);
        SeoProCall::query()->where('created_at', '<', now()->subMonths(self::KEEP_MONTHS))->delete();
    }

    private function find(Site $site, string $requestId): ?SeoProCall
    {
        return SeoProCall::query()->where('site_id', $site->id)->where('request_id', $requestId)
            ->where('created_at', '>', now()->subHours(self::KEEP_HOURS))->first();
    }

    /**
     * Once only: a call that was already taken for dead is not booked again.
     *
     * @param  array<string, mixed>  $values
     */
    private function close(SeoProCall $call, array $values, ?float $costUsd): bool
    {
        return SeoProCall::query()->whereKey($call->id)->whereIn('state', [SeoProCall::RESERVED, SeoProCall::QUEUED])
            ->update($values + ['running_until' => null] + self::cost($costUsd)) === 1;
    }

    /** @return array{cost_micros?: int} nothing when nobody knows, so what is booked stays */
    private static function cost(?float $usd): array
    {
        return $usd === null ? [] : ['cost_micros' => max(0, (int) ceil(round($usd * 1_000_000, 3)))];
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONE);
    }
}
