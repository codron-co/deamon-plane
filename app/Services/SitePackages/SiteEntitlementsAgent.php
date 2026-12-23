<?php

namespace App\Services\SitePackages;

use App\Models\Site;
use App\Models\SiteAgreement;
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
 * Pushes a site's entitlements to its CMS over the signed agent
 * (POST /internal/control/v1/entitlements) and records the outcome on the
 * agreement. A site without an agreement row is never called.
 */
final class SiteEntitlementsAgent
{
    use RetriesThrottledAgentRequests;

    /** Longer than one push can take (agent timeout × retries), so a crashed worker frees it. */
    public const LOCK_SECONDS = 120;

    /** Reasons the same body hits again: the job does not retry them. */
    public const PERMANENT_ERRORS = ['unsupported', 'no_agent_secret', 'no_base_url', 'stale_revision'];

    public static function lockKey(Site $site): string
    {
        return 'site-entitlements-push:'.$site->id;
    }

    /**
     * Push and record under a per-site lock; the body is built inside it, so two
     * pushes cannot finish out of order with an older revision.
     *
     * @param  bool  $ignoreCapability  right after a deploy the stored health still describes
     *                                  the old CMS; try anyway and read a 404/405 as unsupported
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

    /** Revision the CMS holds now (signed GET); null when it cannot be read. */
    public function remoteRevision(Site $site): ?int
    {
        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null || ! $site->hasAgentSecret()) {
            return null;
        }

        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, '');
        try {
            $response = $this->sendWithRetry(fn (): Response => Http::timeout(self::timeout())
                ->acceptJson()
                ->withHeaders($signed['headers'])
                ->get($baseUrl.ControlPlaneAgentContract::entitlementsPath()));
        } catch (Throwable) {
            return null;
        }

        $revision = $response->successful() ? $response->json('entitlements.revision') : null;

        return is_int($revision) && $revision >= 0 ? $revision : null;
    }

    private function pushUnlocked(Site $site, bool $retryConnection, bool $ignoreCapability): bool
    {
        $agreement = SiteAgreement::query()->where('site_id', $site->id)->first();
        $site->setRelation('agreement', $agreement);
        if (! $agreement instanceof SiteAgreement) {
            return false;
        }

        if (! $site->hasAgentSecret()) {
            return $this->fail($site, $agreement, 'no_agent_secret');
        }

        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return $this->fail($site, $agreement, 'no_base_url');
        }

        // A successful health without `entitlements` is an older CMS. No health yet, or a
        // failed one: try, an older CMS answers 404 and is recorded as such.
        if (! $ignoreCapability && $site->reportedDeamonVersion() !== null && ! $site->supportsEntitlements()) {
            return $this->fail($site, $agreement, 'unsupported');
        }

        $fields = SiteEntitlements::body($agreement, $site);
        $body = ControlPlaneAgentContract::encodeJson($fields);
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);

        try {
            $response = $this->sendWithRetry(
                fn (): Response => Http::timeout(self::timeout())
                    ->acceptJson()
                    ->withHeaders($signed['headers'])
                    ->withBody($body, 'application/json')
                    ->post($baseUrl.ControlPlaneAgentContract::entitlementsPath()),
                retryConnection: $retryConnection,
            );
        } catch (ConnectionException) {
            return $this->fail($site, $agreement, 'timeout');
        } catch (Throwable) {
            return $this->fail($site, $agreement, 'http_error');
        }

        $json = $response->json();
        $json = is_array($json) ? $json : null;
        if ($response->failed() || ($json['ok'] ?? false) !== true || ($json['entitlements']['revision'] ?? null) !== $agreement->revision) {
            return $this->fail($site, $agreement, self::failureReason($site, $agreement, $response, $json));
        }

        $this->record($agreement, [
            'pushed_revision' => $agreement->revision,
            'pushed_at' => now(),
            'pushed_connection' => SiteEntitlements::connectionHash($fields),
            'push_failed_at' => null,
            'push_error' => null,
        ]);
        $this->rememberReported($site, $json['entitlements']);

        return true;
    }

    /**
     * The CMS answered with what it holds now. Keep it in the stored health, so screens and
     * the module gate do not show the old package or mode until the next health poll.
     *
     * @param  array<string, mixed>  $entitlements
     */
    private function rememberReported(Site $site, array $entitlements): void
    {
        $payload = Site::query()->whereKey($site->getKey())->first()?->last_health_payload;
        if (! is_array($payload) || ! is_array($payload['entitlements'] ?? null)) {
            return;
        }

        $known = array_intersect_key($entitlements, array_flip(['assigned', 'revision', 'mode', 'package']));
        $payload['entitlements'] = [...$payload['entitlements'], ...$known];
        $site->forceFill(['last_health_payload' => $payload])->saveQuietly();
    }

    /**
     * A 404/405 means "older CMS" only when the CMS itself says so. A site that already
     * knew packages, or an answer that is not JSON (a proxy while the container restarts),
     * is a passing fault: `http_404` is retried, `unsupported` is not.
     *
     * @param  array<string, mixed>|null  $json
     */
    private static function failureReason(Site $site, SiteAgreement $agreement, Response $response, ?array $json): string
    {
        $error = is_string($json['error'] ?? null) ? $json['error'] : null;

        $knowsPackages = $site->supportsEntitlements() || $agreement->pushed_revision !== null;

        return match (true) {
            in_array($response->status(), [404, 405], true) && $json !== null && ! $knowsPackages => 'unsupported',
            $response->status() === 409 => 'stale_revision',
            $response->status() === 422 && $error !== null => Str::limit(
                trim($error.': '.(is_string($json['message'] ?? null) ? trim($json['message']) : ''), ': '),
                250,
                '…',
            ),
            $response->failed() => 'http_'.$response->status(),
            default => 'invalid_response',
        };
    }

    private function fail(Site $site, SiteAgreement $agreement, string $reason): bool
    {
        $this->record($agreement, ['push_failed_at' => now(), 'push_error' => $reason]);
        Log::warning('Site entitlements push failed', ['site_id' => $site->id, 'site_slug' => $site->slug, 'revision' => $agreement->revision, 'reason' => $reason]);

        return false;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(SiteAgreement $agreement, array $attributes): void
    {
        // Base query: a push outcome is not a change of the agreement.
        SiteAgreement::query()->whereKey($agreement->getKey())->toBase()->update($attributes);
        $agreement->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));
    }

    private static function timeout(): int
    {
        return max(1, (int) config('ops.agent.timeout_seconds', 10));
    }
}
