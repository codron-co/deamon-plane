<?php

namespace App\Services\TrustedIps;

use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pushes the platform-wide trusted agent IP list to one CMS over the signed agent
 * (POST /internal/control/v1/trusted-ips, body `{"ips": [...]}`; the CMS replaces
 * its list). The outcome lands on sites.trusted_ips_* for the panel and MCP.
 */
final class SiteTrustedIpsAgent
{
    use RetriesThrottledAgentRequests;

    /** Longer than one push can take (agent timeout × retries), so a crashed worker frees it. */
    public const LOCK_SECONDS = 120;

    public static function lockKey(Site $site): string
    {
        return 'trusted-ips-push:'.$site->id;
    }

    /**
     * Push and record under a per-site lock, so two pushes (save fan-out, deploy,
     * reconcile, manual) cannot finish out of order and record an older list as
     * the site's state. The list is read inside the lock: the latest one wins.
     *
     * @param  bool  $ignoreCapability  right after a deploy the stored health still
     *                                  describes the old CMS; try anyway and read a 404/405 as cms_too_old
     * @return bool|null null = another push for this site is running; nothing was sent or recorded
     */
    public function push(Site $site, bool $retryConnection = false, bool $ignoreCapability = false): ?bool
    {
        $lock = Cache::lock(self::lockKey($site), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->pushUnlocked($site, $retryConnection, $ignoreCapability);
        } finally {
            $lock->release();
        }
    }

    private function pushUnlocked(Site $site, bool $retryConnection, bool $ignoreCapability): bool
    {
        $setting = TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            return false;
        }

        if (! $site->hasAgentSecret()) {
            $this->record($site, 'no_agent_secret');

            return false;
        }

        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            $this->record($site, 'no_base_url');

            return false;
        }

        // A successful health without `trusted_ips` means an older CMS. No health yet,
        // or a failed one: try, an older CMS answers 404 and is recorded as such.
        if (! $ignoreCapability && $site->reportedDeamonVersion() !== null && ! $site->supportsTrustedIps()) {
            $this->record($site, 'cms_too_old');

            return false;
        }

        $ips = $setting->ips();
        $body = ControlPlaneAgentContract::encodeJson(['ips' => $ips]);
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);

        try {
            $response = $this->sendWithRetry(
                fn (): Response => Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    ->withHeaders($signed['headers'])
                    ->withBody($body, 'application/json')
                    ->post($baseUrl.ControlPlaneAgentContract::trustedIpsPath()),
                retryConnection: $retryConnection,
            );
        } catch (ConnectionException) {
            $this->record($site, 'timeout');

            return false;
        } catch (Throwable) {
            $this->record($site, 'http_error');

            return false;
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || ($json['ok'] ?? false) !== true || ! is_array($json['trusted_ips'] ?? null)) {
            $this->record($site, $this->failureReason($site, $response, is_array($json) ? $json : null));

            return false;
        }

        $this->record($site, null, TrustedAgentIpList::hash($ips));

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function failureReason(Site $site, Response $response, ?array $json): string
    {
        if (in_array($response->status(), [404, 405], true) && ! $site->supportsTrustedIps()) {
            return 'cms_too_old';
        }

        $error = is_string($json['error'] ?? null) ? $json['error'] : null;
        if ($error !== null && $response->status() === 422) {
            $message = is_string($json['message'] ?? null) ? trim($json['message']) : '';

            return Str::limit($message !== '' ? $error.': '.$message : $error, 250, '…');
        }

        return $response->failed() ? 'http_'.$response->status() : 'invalid_response';
    }

    private function record(Site $site, ?string $reason, ?string $hash = null): void
    {
        $attributes = $reason === null
            ? ['trusted_ips_pushed_at' => now(), 'trusted_ips_pushed_hash' => $hash, 'trusted_ips_push_failed_at' => null, 'trusted_ips_push_error' => null]
            : ['trusted_ips_push_failed_at' => now(), 'trusted_ips_push_error' => $reason];

        // Base query: a push outcome is not an operator change to the site.
        Site::query()->whereKey($site->getKey())->toBase()->update($attributes);
        $site->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));

        if ($reason !== null) {
            Log::warning('Trusted agent IP push failed', ['site_id' => $site->id, 'site_slug' => $site->slug, 'reason' => $reason]);
        }
    }
}
