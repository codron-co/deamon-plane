<?php

namespace App\Services\SiteAssistant;

use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\TrustedIps\TrustedAgentIpState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a worker uses: which sites have something waiting, take one request, keep it, give it back.
 * Every step asks the switch first, so a stop takes effect at the next step at the latest.
 */
final class AssistantQueue
{
    /** Plane's own refusal: closed for the site or stopped for all. */
    public const CLOSED = 'closed';

    public function __construct(private readonly AssistantClient $client) {}

    /** The site said, or its health showed, that a request waits. The oldest mark stays. */
    public static function markWaiting(Site $site): void
    {
        Site::query()->whereKey($site->id)->whereNull('assistant_waiting_at')->toBase()->update(['assistant_waiting_at' => now()]);
    }

    /** @return Collection<int, Site> longest waiting first */
    public function waitingSites(int $limit = 20): Collection
    {
        if (SiteAssistantSetting::stopped()) {
            return new Collection;
        }

        return Site::query()
            ->where('assistant_enabled', true)
            ->whereNotNull('assistant_waiting_at')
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

        $askedAt = now()->startOfSecond();
        $result = $this->client->requests($site);
        if (! $result->ok) {
            return $result;
        }

        $free = array_values(array_filter($result->data['requests'], static fn (array $row): bool => $row['claimed_until'] === null));
        if ($free === []) {
            Site::query()->whereKey($site->id)->where('assistant_waiting_at', '<', $askedAt)->toBase()->update(['assistant_waiting_at' => null]);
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

        $result = $this->client->claim($site, $request, $worker);
        if (! $result->ok) {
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
     * when it is still being drafted, another worker may take it. Data `status`.
     */
    public function finish(Site $site, AssistantClaim $claim, bool $handOver = false): AssistantResult
    {
        return $this->client->finish($site, $claim->id, $claim->worker, $handOver);
    }
}
