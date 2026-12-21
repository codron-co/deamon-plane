<?php

namespace App\Services\DeamonMcp;

use App\Models\DeamonMcpSiteClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Plane as an OAuth client of one site's CMS OAuth server (routes/mcp-oauth.php in the CMS).
 * Endpoints are fixed paths on the verified site origin, never taken from a document.
 * Tokens pass through here in memory only: nothing here logs a request or response body.
 */
final class DeamonMcpSiteOAuth
{
    /** No ChatGPT / Claude word: the CMS refuses brand names for an unknown redirect host. */
    public const CLIENT_NAME = 'CodRon Deamon Bağlantısı';

    public const SCOPE = 'mcp:admin offline_access';

    /** The CMS drops never-used client registrations after 24 h; register again before that. */
    public const UNUSED_REGISTRATION_TTL_HOURS = 20;

    /** A refresh happens inside a gateway request: keep it short (docs: worst case per request). */
    public const REFRESH_TIMEOUT_SECONDS = 10;

    /**
     * @throws DeamonMcpSiteException
     */
    public function ensureRegistered(DeamonMcpSiteClient $siteClient, bool $force = false): string
    {
        $stale = $siteClient->last_token_at === null
            && ($siteClient->registered_at === null || $siteClient->registered_at->lt(now()->subHours(self::UNUSED_REGISTRATION_TTL_HOURS)));

        if (! $force && filled($siteClient->client_id) && ! $stale) {
            return (string) $siteClient->client_id;
        }

        try {
            $response = $this->http()->asJson()->post($siteClient->base_url.'/oauth/mcp/register', [
                'client_name' => self::CLIENT_NAME,
                'redirect_uris' => [DeamonMcpUrls::siteCallback()],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
                'scope' => self::SCOPE,
            ]);
        } catch (ConnectionException) {
            throw new DeamonMcpSiteException('site_unreachable');
        }

        $clientId = $response->json('client_id');
        if (! $response->successful() || ! is_string($clientId) || $clientId === '' || strlen($clientId) > 128) {
            throw new DeamonMcpSiteException('registration_failed', '', $this->siteError($response));
        }

        $siteClient->forceFill(['client_id' => $clientId, 'registered_at' => now(), 'last_token_at' => null])->save();

        return $clientId;
    }

    public function authorizeUrl(DeamonMcpSiteClient $siteClient, string $state, string $challenge): string
    {
        return $siteClient->base_url.'/admin/oauth/mcp/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => (string) $siteClient->client_id,
            'redirect_uri' => DeamonMcpUrls::siteCallback(),
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => self::SCOPE,
            'resource' => $siteClient->resource,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int, scope: string}
     *
     * @throws DeamonMcpSiteException
     */
    public function exchangeCode(DeamonMcpSiteClient $siteClient, string $code, string $verifier): array
    {
        $tokens = $this->tokenRequest($siteClient, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => DeamonMcpUrls::siteCallback(),
            'client_id' => (string) $siteClient->client_id,
            'code_verifier' => $verifier,
            'resource' => $siteClient->resource,
        ]);

        $siteClient->forceFill(['last_token_at' => now()])->save();

        return $tokens;
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int, scope: string}
     *
     * @throws DeamonMcpSiteException
     */
    public function refresh(DeamonMcpSiteClient $siteClient, string $refreshToken, int $timeout = self::REFRESH_TIMEOUT_SECONDS): array
    {
        return $this->tokenRequest($siteClient, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => (string) $siteClient->client_id,
        ], max(1, min($timeout, self::REFRESH_TIMEOUT_SECONDS)));
    }

    /** RFC 7009, best effort: a failure never blocks a local revoke. */
    public function revoke(DeamonMcpSiteClient $siteClient, ?string $token): void
    {
        if (! filled($token) || ! filled($siteClient->client_id)) {
            return;
        }

        try {
            $this->http()->asForm()->post($siteClient->base_url.'/oauth/mcp/revoke', [
                'token' => $token,
                'client_id' => (string) $siteClient->client_id,
            ]);
        } catch (ConnectionException) {
            // The site forgets the connection anyway once its refresh token expires.
        }
    }

    /**
     * @param  array<string, string>  $form
     * @return array{access_token: string, refresh_token: string, expires_in: int, scope: string}
     *
     * @throws DeamonMcpSiteException
     */
    private function tokenRequest(DeamonMcpSiteClient $siteClient, array $form, int $timeout = 15): array
    {
        try {
            $response = $this->http($timeout)->asForm()->post($siteClient->base_url.'/oauth/mcp/token', $form);
        } catch (ConnectionException) {
            throw new DeamonMcpSiteException('site_unreachable');
        }

        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');

        if (! $response->successful() || ! is_string($access) || $access === '' || ! is_string($refresh) || $refresh === '') {
            $description = $response->json('error_description');

            throw new DeamonMcpSiteException(
                'token_failed',
                is_string($description) ? mb_substr($description, 0, 300) : '',
                $this->siteError($response),
            );
        }

        $expires = $response->json('expires_in');

        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'expires_in' => is_numeric($expires) ? max(60, (int) $expires) : 3600,
            'scope' => is_string($response->json('scope')) ? mb_substr((string) $response->json('scope'), 0, 120) : self::SCOPE,
        ];
    }

    private function siteError(Response $response): string
    {
        $error = $response->json('error');

        return is_string($error) ? mb_substr($error, 0, 64) : '';
    }

    private function http(int $timeout = 15): PendingRequest
    {
        return Http::withoutRedirecting()->acceptJson()->connectTimeout(min(5, $timeout))->timeout($timeout);
    }
}
