<?php

namespace App\Services\SiteApps;

use App\Models\Site;
use App\Models\SiteMobileApp;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives the CMS the identity of its mobile app (POST /internal/control/v1/site-app/configure, signed)
 * and remembers the outcome. Keys and the push switch stay in Plane.
 */
final class SiteAppConfigurer
{
    use RetriesThrottledAgentRequests;

    public const TOO_OLD = 'cms_too_old';

    /** Asking again at once gives the same answer: the job does not repeat these. */
    public const PERMANENT_ERRORS = [self::TOO_OLD, 'no_agent_secret', 'no_base_url', 'http_422'];

    /**
     * @return array{ios_bundle_id: string|null, apple_team_id: string|null, android_package: string|null, android_sha256: list<string>, supported_tabs: list<string>}
     */
    public static function body(SiteMobileApp $app): array
    {
        return [
            'ios_bundle_id' => $app->ios_bundle_id,
            'apple_team_id' => $app->apple_team_id,
            'android_package' => $app->android_package,
            'android_sha256' => array_values($app->android_sha256 ?? []),
            'supported_tabs' => array_values($app->supported_tabs ?? []),
        ];
    }

    public static function hash(SiteMobileApp $app): string
    {
        return hash('sha256', ControlPlaneAgentContract::encodeJson(self::body($app)));
    }

    /** A record exists and the site has not accepted its current state. */
    public static function needsPush(Site $site): bool
    {
        $app = SiteMobileApp::forSite($site);

        return $app->exists && $app->configured_hash !== self::hash($app);
    }

    public function push(Site $site, SiteMobileApp $app, bool $retryConnection = false): bool
    {
        if (! $site->hasAgentSecret()) {
            return $this->fail($app, 'no_agent_secret');
        }
        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return $this->fail($app, 'no_base_url');
        }

        $body = ControlPlaneAgentContract::encodeJson(self::body($app));
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);
        try {
            $response = $this->sendWithRetry(
                fn (): Response => Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    ->withHeaders($signed['headers'])
                    ->withBody($body, 'application/json')
                    ->post($baseUrl.ControlPlaneAgentContract::SITE_APP_CONFIGURE_PATH),
                retryConnection: $retryConnection,
            );
        } catch (ConnectionException) {
            return $this->fail($app, 'timeout');
        } catch (Throwable) {
            return $this->fail($app, 'http_error');
        }

        $json = $response->json();
        if ($response->successful() && is_array($json) && ($json['ok'] ?? null) === true) {
            $app->forceFill([
                'configured_hash' => hash('sha256', $body),
                'configured_at' => now(),
                'configure_failed_at' => null,
                'configure_error' => null,
            ])->save();

            return true;
        }

        return $this->fail($app, match (true) {
            // Only a JSON 404 comes from the CMS itself; a proxy page while the container restarts does not.
            $response->status() === 404 && is_array($json) => self::TOO_OLD,
            $response->successful() => 'invalid_response',
            default => 'http_'.$response->status(),
        });
    }

    /** Text of a stored error code. */
    public static function errorText(string $code): string
    {
        return (string) (Lang::has('site_app.errors.'.$code) ? __('site_app.errors.'.$code) : __('site_app.errors.other', ['code' => $code]));
    }

    private function fail(SiteMobileApp $app, string $reason): bool
    {
        $app->forceFill(['configure_failed_at' => now(), 'configure_error' => $reason])->save();
        Log::warning('site_app.configure_failed', ['site_id' => $app->site_id, 'reason' => $reason]);

        return false;
    }
}
