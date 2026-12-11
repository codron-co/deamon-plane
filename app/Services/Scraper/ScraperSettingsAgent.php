<?php

namespace App\Services\Scraper;

use App\Models\ScraperWallet;
use App\Models\Site;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes the scraping settings to the CMS over the signed agent
 * (POST /internal/control/v1/scraping {enabled, worker_url, site_slug, site_token}).
 * The body carries the site token: never logged, and a response that echoes
 * it counts as a failure. Returns null on success or a short error code.
 */
final class ScraperSettingsAgent
{
    use RetriesThrottledAgentRequests;

    public function __construct(private readonly ScraperLedger $ledger = new ScraperLedger) {}

    public function push(Site $site, bool $enabled = true, bool $retryConnection = false): ?string
    {
        $wallet = $this->ledger->wallet($site);

        $workerUrl = rtrim(trim((string) config('scraper.worker_url')), '/');
        $token = ScraperSiteToken::for($site);
        if ($token === null || $workerUrl === '') {
            return $this->record($wallet, 'not_configured');
        }

        if (! $site->hasAgentSecret()) {
            return $this->record($wallet, 'no_agent_secret');
        }

        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return $this->record($wallet, 'no_base_url');
        }

        $body = ControlPlaneAgentContract::encodeJson([
            'enabled' => $enabled,
            'worker_url' => $workerUrl,
            'site_slug' => (string) $site->slug,
            'site_token' => $token,
        ]);
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);

        try {
            $response = $this->sendWithRetry(
                fn (): Response => Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    ->withHeaders($signed['headers'])
                    ->withBody($body, 'application/json')
                    ->post($baseUrl.ControlPlaneAgentContract::SCRAPING_PATH),
                retryConnection: $retryConnection,
            );
        } catch (ConnectionException) {
            return $this->record($wallet, 'timeout');
        } catch (Throwable) {
            return $this->record($wallet, 'http_error');
        }

        if (str_contains((string) $response->body(), $token)) {
            return $this->record($wallet, 'secret_echoed');
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || ($json['ok'] ?? false) !== true) {
            return $this->record($wallet, $response->failed() ? 'http_'.$response->status() : 'invalid_response');
        }

        return $this->record($wallet, null);
    }

    private function record(ScraperWallet $wallet, ?string $reason): ?string
    {
        $attributes = $reason === null
            ? ['settings_pushed_at' => now(), 'settings_push_failed_at' => null, 'settings_push_error' => null]
            : ['settings_push_failed_at' => now(), 'settings_push_error' => $reason];

        ScraperWallet::query()->whereKey($wallet->id)->toBase()->update($attributes);

        if ($reason !== null) {
            Log::warning('Scraping settings push failed', ['site_id' => $wallet->site_id, 'reason' => $reason]);
        }

        return $reason;
    }
}
