<?php

namespace App\Services\DeamonMcp;

use App\Models\AuditLog;
use App\Models\DeamonMcpClient;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpRefreshToken;
use App\Models\DeamonMcpSiteClient;
use App\Models\Site;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Lifecycle of a linked site: create, keep the site token fresh (rotating refresh under a lock),
 * revoke, mark broken. Site tokens are encrypted at rest and never written to a log or audit row.
 */
final class DeamonMcpConnections
{
    /** Refresh the site token this long before it expires instead of waiting for a 401. */
    public const SITE_REFRESH_MARGIN_SECONDS = 60;

    public function __construct(
        private readonly DeamonMcpSiteOAuth $siteOAuth,
    ) {}

    /**
     * @param  array{access_token: string, refresh_token: string, expires_in: int, scope: string}  $siteTokens
     */
    public function create(Site $site, DeamonMcpClient $client, string $siteOrigin, array $siteTokens, string $scope, ?string $ip): DeamonMcpConnection
    {
        $connection = DeamonMcpConnection::query()->create([
            'site_id' => $site->id,
            'deamon_mcp_client_id' => $client->id,
            'status' => DeamonMcpConnection::STATUS_ACTIVE,
            'site_origin' => $siteOrigin,
            'site_access_token' => $siteTokens['access_token'],
            'site_refresh_token' => $siteTokens['refresh_token'],
            'site_token_expires_at' => now()->addSeconds($siteTokens['expires_in']),
            'site_scope' => $siteTokens['scope'],
            'scope' => $scope,
        ]);

        $this->audit('deamon_mcp.connected', $connection, null, ['client' => $client->name, 'redirect_host' => parse_url((string) ($client->redirect_uris[0] ?? ''), PHP_URL_HOST)], $ip);

        return $connection;
    }

    /**
     * The site access token to send now, refreshed first when it is about to expire.
     * Null when the connection is no longer usable.
     *
     * @throws DeamonMcpSiteException site unreachable during a refresh
     */
    public function siteAccessToken(DeamonMcpConnection $connection, int $budgetSeconds = DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS): ?string
    {
        $expires = $connection->site_token_expires_at;
        if ($expires !== null && $expires->lte(now()->addSeconds(self::SITE_REFRESH_MARGIN_SECONDS))) {
            return $this->refreshSiteToken($connection, (string) $connection->site_access_token, $budgetSeconds);
        }

        return filled($connection->site_access_token) ? (string) $connection->site_access_token : null;
    }

    /**
     * Rotates the site tokens once. Concurrent callers wait on a lock; whoever comes second
     * finds a newer token and uses it instead of spending the refresh token again.
     * Null (and the connection marked broken) when the site refuses the refresh.
     *
     * @throws DeamonMcpSiteException site unreachable
     */
    public function refreshSiteToken(DeamonMcpConnection $connection, string $staleAccessToken, int $budgetSeconds = DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS): ?string
    {
        // The wait for another caller's refresh and the call itself share the budget.
        $budget = max(1, min($budgetSeconds, DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS));
        $wait = max(1, intdiv($budget, 2));
        $callTimeout = max(1, $budget - $wait);

        try {
            return Cache::lock('deamon-mcp-site-refresh:'.$connection->id, 30)->block($wait, function () use ($connection, $staleAccessToken, $callTimeout): ?string {
                $connection->refresh();
                if (! $connection->isActive()) {
                    return null;
                }

                $current = (string) $connection->site_access_token;
                if ($current !== '' && ! hash_equals($current, $staleAccessToken)
                    && ($connection->site_token_expires_at === null || $connection->site_token_expires_at->isFuture())) {
                    return $current;
                }

                $siteClient = DeamonMcpSiteClient::query()->where('site_id', $connection->site_id)->first();
                $refreshToken = (string) $connection->site_refresh_token;
                if (! $siteClient instanceof DeamonMcpSiteClient || $refreshToken === '') {
                    $this->markBroken($connection, 'site_refresh_missing');

                    return null;
                }

                if ($siteClient->base_url !== $connection->site_origin) {
                    $this->markBroken($connection, 'origin_changed');

                    return null;
                }

                try {
                    $tokens = $this->siteOAuth->refresh($siteClient, $refreshToken, $callTimeout);
                } catch (DeamonMcpSiteException $e) {
                    if ($e->isGrantRejected()) {
                        $this->markBroken($connection, 'site_refresh_rejected');

                        return null;
                    }

                    throw $e;
                }

                $connection->forceFill([
                    'site_access_token' => $tokens['access_token'],
                    'site_refresh_token' => $tokens['refresh_token'],
                    'site_token_expires_at' => now()->addSeconds($tokens['expires_in']),
                    'site_scope' => $tokens['scope'],
                ])->save();

                return $tokens['access_token'];
            });
        } catch (LockTimeoutException) {
            throw new DeamonMcpSiteException('refresh_busy');
        }
    }

    public function revoke(DeamonMcpConnection $connection, string $reason, ?User $actor = null, ?string $ip = null): void
    {
        if ($connection->status === DeamonMcpConnection::STATUS_REVOKED) {
            return;
        }

        $siteRefresh = $connection->site_refresh_token;
        $before = ['status' => $connection->status];

        $this->disable($connection, DeamonMcpConnection::STATUS_REVOKED, $reason);

        $siteClient = DeamonMcpSiteClient::query()->where('site_id', $connection->site_id)->first();
        if ($siteClient instanceof DeamonMcpSiteClient) {
            $this->siteOAuth->revoke($siteClient, $siteRefresh);
        }

        $this->audit('deamon_mcp.revoked', $connection, $before, ['status' => DeamonMcpConnection::STATUS_REVOKED, 'reason' => $reason], $ip, $actor);
    }

    public function markBroken(DeamonMcpConnection $connection, string $reason): void
    {
        if (! $connection->isActive()) {
            return;
        }

        $this->disable($connection, DeamonMcpConnection::STATUS_BROKEN, $reason);
        $this->audit('deamon_mcp.broken', $connection, ['status' => DeamonMcpConnection::STATUS_ACTIVE], ['status' => DeamonMcpConnection::STATUS_BROKEN, 'reason' => $reason], null);
    }

    private function disable(DeamonMcpConnection $connection, string $status, string $reason): void
    {
        $connection->forceFill([
            'status' => $status,
            'status_reason' => mb_substr($reason, 0, 120),
            'revoked_at' => now(),
            'access_token_hash' => null,
            'access_expires_at' => null,
            'site_access_token' => null,
            'site_refresh_token' => null,
        ])->save();

        DeamonMcpRefreshToken::query()
            ->where('deamon_mcp_connection_id', $connection->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Audit row about a site without a connection (e.g. a refused code exchange). No token ever.
     *
     * @param  array<string, mixed>  $after
     */
    public function auditSite(string $action, Site $site, array $after, ?string $ip): void
    {
        AuditLog::query()->create([
            'actor_user_id' => null,
            'action' => $action,
            'subject_type' => Site::class,
            'subject_id' => (string) $site->id,
            'before' => null,
            'after' => $after,
            'ip' => $ip,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(string $action, DeamonMcpConnection $connection, ?array $before, ?array $after, ?string $ip, ?User $actor = null): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => Site::class,
            'subject_id' => (string) $connection->site_id,
            'before' => $before,
            'after' => ($after ?? []) + ['connection_id' => $connection->id],
            'ip' => $ip,
        ]);
    }
}
