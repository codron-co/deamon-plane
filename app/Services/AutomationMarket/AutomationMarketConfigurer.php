<?php

namespace App\Services\AutomationMarket;

use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\TrustedIps\TrustedAgentIpState;
use App\Support\ControlPlaneAgentSignature;
use App\Support\PublicAppUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a CMS where the automation market is (POST /internal/control/v1/automation-market/configure,
 * signed) and remembers what it accepted. A CMS without the endpoint is `unsupported`: not a
 * failure, tried again after its next deploy or a week later.
 */
final class AutomationMarketConfigurer
{
    use RetriesThrottledAgentRequests;

    public const UNSUPPORTED = 'unsupported';

    /** Reasons the same request hits again at once: the job does not retry them. */
    public const PERMANENT_ERRORS = [self::UNSUPPORTED, 'no_agent_secret', 'no_base_url', 'http_422'];

    private const RETRY_UNSUPPORTED_DAYS = 7;

    /**
     * @return array{schema: int, enabled: bool, plane_base_url: string, plane_site_id: string}
     */
    public static function body(Site $site): array
    {
        return [
            'schema' => 1,
            'enabled' => (bool) config('ops.automation_market.enabled', true),
            'plane_base_url' => PublicAppUrl::forAgents(),
            'plane_site_id' => (string) $site->id,
        ];
    }

    /** The current body has not been accepted yet. */
    public static function needsPush(Site $site): bool
    {
        if (! $site->hasAgentSecret()) {
            return false;
        }
        $state = AutomationMarketSite::query()->find($site->id);

        return $state?->configured_hash !== self::hash($site);
    }

    public function push(Site $site, bool $retryConnection = false): bool
    {
        if (! $site->hasAgentSecret()) {
            return $this->fail($site, 'no_agent_secret');
        }
        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return $this->fail($site, 'no_base_url');
        }

        $body = ControlPlaneAgentContract::encodeJson(self::body($site));
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);
        try {
            $response = $this->sendWithRetry(
                fn (): Response => Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    ->withHeaders($signed['headers'])
                    ->withBody($body, 'application/json')
                    ->post($baseUrl.ControlPlaneAgentContract::automationMarketConfigurePath()),
                retryConnection: $retryConnection,
            );
        } catch (ConnectionException) {
            return $this->fail($site, 'timeout');
        } catch (Throwable) {
            return $this->fail($site, 'http_error');
        }

        $json = $response->json();
        if ($response->successful() && is_array($json) && ($json['ok'] ?? null) === true) {
            $this->record($site, [
                'configured_hash' => self::hash($site),
                'configured_at' => now(),
                'configure_failed_at' => null,
                'configure_error' => null,
            ]);

            return true;
        }

        // Only a JSON 404/405 comes from the CMS itself; a proxy page while the container restarts does not.
        $knewIt = AutomationMarketSite::query()->whereKey($site->id)->whereNotNull('configured_at')->exists();
        if (in_array($response->status(), [404, 405], true) && is_array($json) && ! $knewIt) {
            $this->record($site, ['configure_failed_at' => now(), 'configure_error' => self::UNSUPPORTED]);

            return false;
        }

        return $this->fail($site, $response->failed() ? 'http_'.$response->status() : 'invalid_response');
    }

    /**
     * Hourly net for what the push after a deploy missed: a few sites at a time, one after the
     * other, only those that do not hold the current address.
     *
     * @return int sites called
     */
    public function reconcile(): int
    {
        $limit = max(0, (int) config('ops.automation_market.configure_per_hour', 10));
        $called = 0;
        if ($limit === 0) {
            return 0;
        }

        $sites = Site::query()
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->leftJoin('automation_market_sites as market', 'market.site_id', '=', 'sites.id')
            ->where(static fn (Builder $query): Builder => $query
                ->whereNull('market.configure_error')
                ->orWhere('market.configure_error', '!=', self::UNSUPPORTED)
                ->orWhere('market.configure_failed_at', '<', now()->subDays(self::RETRY_UNSUPPORTED_DAYS)))
            ->orderByRaw('market.configure_failed_at is not null')
            ->orderBy('market.configure_failed_at')
            ->orderBy('sites.id')
            ->select('sites.*', 'market.configured_hash as market_hash')
            ->get();

        foreach ($sites as $site) {
            if ($called >= $limit) {
                break;
            }
            if (! $site->hasAgentSecret() || $site->getAttribute('market_hash') === self::hash($site)) {
                continue;
            }
            $called++;
            $this->push($site);
        }

        return $called;
    }

    private static function hash(Site $site): string
    {
        return hash('sha256', ControlPlaneAgentContract::encodeJson(self::body($site)));
    }

    private function fail(Site $site, string $reason): bool
    {
        $this->record($site, ['configure_failed_at' => now(), 'configure_error' => $reason]);
        Log::warning('automation_market.configure_failed', ['site_id' => $site->id, 'site_slug' => $site->slug, 'reason' => $reason]);

        return false;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(Site $site, array $attributes): void
    {
        AutomationMarketSite::query()->insertOrIgnore(['site_id' => $site->id, 'created_at' => now(), 'updated_at' => now()]);
        AutomationMarketSite::query()->whereKey($site->id)->update($attributes);
    }
}
