<?php

namespace App\Services\SiteAssistant;

use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\TrustedIps\TrustedAgentIpState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a worker uses: which sites have something waiting, take one request, keep it, give it back.
 * Every step asks the switch first, so a stop takes effect at the next step at the latest.
 */
final class AssistantQueue
{
    /** Plane's own refusal: closed for the site or stopped for all. */
    public const CLOSED = 'closed';

    private const FIRST_PAUSE_SECONDS = 60;

    private const MAX_PAUSE_SECONDS = 3600;

    /** Refusals that say nothing about the site's other requests. */
    private const ABOUT_THE_REQUEST = ['already_claimed', 'request_unavailable', 'attempts_exhausted'];

    public function __construct(private readonly AssistantClient $client) {}

    /**
     * The site said, or its health showed, that a request waits. The time of the oldest signal stays, but every
     * signal counts, so one that comes while the site is being asked is not lost. A site that speaks is asked
     * again without waiting out its pause.
     */
    public static function markWaiting(Site $site): void
    {
        // One statement: between two, a worker could take the mark off and the signal would be lost.
        Site::query()->whereKey($site->id)->toBase()->update([
            'assistant_waiting_at' => DB::raw("COALESCE(assistant_waiting_at, '".now()->format('Y-m-d H:i:s')."')"),
            'assistant_signals' => DB::raw('assistant_signals + 1'),
            'assistant_retry_at' => null,
        ]);
    }

    /**
     * Longest waiting first. A site that did not answer, or is through its claims of the day, is left out until
     * its pause is over, so it does not take the place of others.
     *
     * @return Collection<int, Site>
     */
    public function waitingSites(int $limit = 20): Collection
    {
        if (SiteAssistantSetting::stopped()) {
            return new Collection;
        }

        return Site::query()
            ->where('assistant_enabled', true)
            ->whereNotNull('assistant_waiting_at')
            ->where(static fn (Builder $query) => $query->whereNull('assistant_retry_at')->orWhere('assistant_retry_at', '<=', now()))
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->orderBy('assistant_waiting_at')->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Requests of the site that nobody holds, oldest first; data `requests`. With none left the mark is taken
     * off, unless the site signalled again meanwhile. A held request brings the mark back through the health
     * poll once its time is up.
     */
    public function requests(Site $site): AssistantResult
    {
        if (! AssistantSwitch::allows($site)) {
            return AssistantResult::failure(self::CLOSED);
        }

        $signals = $this->signals($site);
        $result = $this->client->requests($site);
        if (! $result->ok) {
            $this->pause($site, $signals);

            return $result;
        }
        Site::query()->whereKey($site->id)->where('assistant_misses', '>', 0)->toBase()->update(['assistant_misses' => 0]);

        $free = array_values(array_filter($result->data['requests'], static fn (array $row): bool => $row['claimed_until'] === null));
        if ($free === []) {
            Site::query()->whereKey($site->id)->where('assistant_signals', $signals)->toBase()->update(['assistant_waiting_at' => null]);
        }

        return AssistantResult::success(['requests' => $free]);
    }

    /**
     * @param  string  $worker  8-64 characters `[A-Za-z0-9._-]`, new for every run; repeat it when the answer got lost
     */
    public function claim(Site $site, string $request, string $worker): AssistantClaim|AssistantResult
    {
        if (! AssistantSwitch::allows($site)) {
            return AssistantResult::failure(self::CLOSED);
        }

        $signals = $this->signals($site);
        $result = $this->client->claim($site, $request, $worker);
        if (! $result->ok) {
            if ($result->error === 'daily_limit') {
                $this->pause($site, $signals, self::MAX_PAUSE_SECONDS);
            } elseif (! in_array($result->error, self::ABOUT_THE_REQUEST, true)) {
                $this->pause($site, $signals);
            }

            return $result;
        }

        return new AssistantClaim(
            siteId: (string) $site->id,
            id: $result->data['id'],
            request: $request,
            worker: $worker,
            // Built here, never taken from the answer: the key goes to this site only.
            endpoint: $site->resolvedAgentBaseUrl().ControlPlaneAgentContract::SITE_ASSISTANT_MCP_PATH.$request,
            token: $result->data['token'],
            expiresIn: $result->data['expires_in'],
            lastsUntil: CarbonImmutable::now()->addSeconds($result->data['max_expires_in']),
        );
    }

    /** False: stop working, the request is no longer ours (time up, stopped, answered, taken back). */
    public function renew(Site $site, AssistantClaim $claim): bool
    {
        if ($claim->siteId !== (string) $site->id || ! AssistantSwitch::allows($site)) {
            return false;
        }
        $result = $this->client->renew($site, $claim->id, $claim->worker);
        if ($result->ok) {
            $claim->extend($result->data['expires_in']);
        }

        return $result->ok;
    }

    /**
     * Always called at the end, also after a stop. With `$handOver` the request goes to the team; otherwise,
     * when it is still being drafted, another worker may take it. Data `status` and `handed_over`; the latter is
     * false when another worker took the request meanwhile or the customer wrote again.
     */
    public function finish(Site $site, AssistantClaim $claim, bool $handOver = false): AssistantResult
    {
        return $this->client->finish($site, $claim->id, $claim->worker, $handOver);
    }

    private function signals(Site $site): int
    {
        return (int) Site::query()->whereKey($site->id)->value('assistant_signals');
    }

    /**
     * 1, 2, 4 … minutes after failures in a row, an hour at most. Not when the site signalled since `$signals` was
     * read: a new message is asked about at once.
     */
    private function pause(Site $site, int $signals, ?int $seconds = null): void
    {
        $misses = (int) Site::query()->whereKey($site->id)->value('assistant_misses');
        $seconds ??= (int) min(self::MAX_PAUSE_SECONDS, self::FIRST_PAUSE_SECONDS * 2 ** min($misses, 6));
        Site::query()->whereKey($site->id)->where('assistant_signals', $signals)->toBase()->update(['assistant_misses' => min($misses + 1, 1000), 'assistant_retry_at' => now()->addSeconds($seconds)]);
    }
}
