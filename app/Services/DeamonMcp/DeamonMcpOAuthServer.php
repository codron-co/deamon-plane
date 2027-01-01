<?php

namespace App\Services\DeamonMcp;

use App\Models\DeamonMcpAuthorization;
use App\Models\DeamonMcpClient;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpRefreshToken;
use App\Models\DeamonMcpSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Plane's OAuth 2.1 authorization server for the Deamon MCP gateway, mirroring the CMS one
 * (CMS `App\Services\Mcp\AdminMcpOAuthService`): DCR (public clients only), authorization code +
 * PKCE S256, rotating refresh tokens with a 30 s reuse grace, RFC 7009 revoke.
 *
 * Plaintext codes and tokens exist only in answers; Plane stores their SHA-256.
 */
final class DeamonMcpOAuthServer
{
    public const SCOPE = 'mcp:deamon';

    public const OFFLINE_SCOPE = 'offline_access';

    public const ACCESS_PREFIX = 'dgw_';

    public const REFRESH_PREFIX = 'dgwr_';

    public const CODE_TTL_SECONDS = 60;

    public const ACCESS_TTL_SECONDS = 3600;

    public const REFRESH_TTL_DAYS = 30;

    /** A pending authorization (customer picks and approves the site) lives this long. */
    public const PENDING_TTL_MINUTES = 15;

    public const MAX_REDIRECT_URIS = 5;

    public const MAX_REDIRECT_URI_LENGTH = 512;

    /** A registration that never reached a token is deleted after this long. */
    public const UNUSED_CLIENT_TTL_MINUTES = 60;

    /** Unused registrations per IPv4 /24 or IPv6 /64 per day. */
    public const MAX_UNUSED_CLIENTS_PER_NET_PER_DAY = 20;

    /**
     * Anthropic's published outbound IP ranges. claude.ai registers a new client per connection
     * (DCR, server side) from these addresses, so many unrelated Claude users share a few /24s.
     * Claude registrations from here skip the per-network cap; the per-kind cap still applies.
     * Source: https://platform.claude.com/docs/en/api/ip-addresses (checked 2027-01-01).
     *
     * @var list<string>
     */
    public const ANTHROPIC_EGRESS_RANGES = [
        '160.79.104.0/21',
        '153.61.208.0/20',
    ];

    /**
     * Unused registrations per redirect target, so loopback or extra apps cannot use up the
     * room ChatGPT and Claude need.
     *
     * @var array<string, int>
     */
    public const MAX_UNUSED_CLIENTS_PER_KIND = [
        'chatgpt' => 200,
        'claude' => 200,
        'extra' => 50,
        'loopback' => 50,
    ];

    public const REFRESH_REUSE_GRACE_SECONDS = 30;

    private const RESERVED_NAME_PATTERN = '/chat\s*gpt|open\s*ai|claude|anthropic/i';

    /**
     * The only https redirect URIs accepted at DCR (exact match), besides loopback and the
     * Super Admin's extra list (`deamon_mcp_settings.extra_redirect_uris`).
     *
     * @var array<string, string> uri => app
     */
    public const KNOWN_REDIRECT_URIS = [
        // OpenAI Apps SDK auth docs: the stable URI when the server supports RFC 9207 `iss` (we do).
        'https://chatgpt.com/connector_platform_oauth_redirect' => 'ChatGPT',
        'https://claude.ai/api/mcp/auth_callback' => 'Claude',
        'https://claude.com/api/mcp/auth_callback' => 'Claude',
    ];

    /** OpenAI Apps SDK auth docs: per-connection redirect `https://chatgpt.com/connector/oauth/{callback_id}`. */
    private const CHATGPT_CALLBACK_PATTERN = '#\Ahttps://chatgpt\.com/connector/oauth/[A-Za-z0-9_-]{1,128}\z#';

    /** Higher = less trusted; a registration is filed under its least trusted redirect. */
    private const KIND_RANK = ['chatgpt' => 0, 'claude' => 0, 'extra' => 1, 'loopback' => 2];

    public function __construct(
        private readonly DeamonMcpConnections $connections,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function protectedResourceMetadata(): array
    {
        return [
            'resource' => DeamonMcpUrls::resource(),
            'authorization_servers' => [DeamonMcpUrls::issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Deamon',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function authorizationServerMetadata(): array
    {
        return [
            'issuer' => DeamonMcpUrls::issuer(),
            'authorization_endpoint' => DeamonMcpUrls::authorize(),
            'token_endpoint' => DeamonMcpUrls::token(),
            'registration_endpoint' => DeamonMcpUrls::register(),
            'revocation_endpoint' => DeamonMcpUrls::revoke(),
            'scopes_supported' => [self::SCOPE, self::OFFLINE_SCOPE],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => false,
        ];
    }

    // ---------------------------------------------------------------------
    // Dynamic client registration (RFC 7591)
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function registerClient(array $input, ?string $ip = null): array
    {
        $uris = $input['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECT_URIS || ! array_is_list($uris)) {
            throw new DeamonMcpOAuthException('invalid_redirect_uri', 'redirect_uris must be a list of 1 to '.self::MAX_REDIRECT_URIS.' URIs.');
        }

        self::assertStringList($uris, 'redirect_uris');

        $kind = null;
        foreach ($uris as $uri) {
            $uriKind = self::redirectKind($uri);
            if ($uriKind === null) {
                throw new DeamonMcpOAuthException('invalid_redirect_uri', 'Only the ChatGPT and Claude redirect URIs, loopback addresses (http://localhost, 127.0.0.1, [::1]) and URIs allowlisted by CodRon are accepted.');
            }
            if ($kind === null || self::KIND_RANK[$uriKind] > self::KIND_RANK[$kind]) {
                $kind = $uriKind;
            }
        }

        $grantTypes = $input['grant_types'] ?? ['authorization_code', 'refresh_token'];
        if (! is_array($grantTypes)) {
            throw new DeamonMcpOAuthException('invalid_client_metadata', 'grant_types must be a list of strings.');
        }
        self::assertStringList($grantTypes, 'grant_types');
        if (array_diff($grantTypes, ['authorization_code', 'refresh_token']) !== [] || ! in_array('authorization_code', $grantTypes, true)) {
            throw new DeamonMcpOAuthException('invalid_client_metadata', 'Only authorization_code and refresh_token grants are supported.');
        }

        $responseTypes = $input['response_types'] ?? ['code'];
        if (! is_array($responseTypes)) {
            throw new DeamonMcpOAuthException('invalid_client_metadata', 'response_types must be a list of strings.');
        }
        self::assertStringList($responseTypes, 'response_types');
        if (array_values(array_unique($responseTypes)) !== ['code']) {
            throw new DeamonMcpOAuthException('invalid_client_metadata', 'Only the "code" response type is supported.');
        }

        $name = is_string($input['client_name'] ?? null) ? self::cleanName($input['client_name']) : '';
        if ($name === '') {
            $name = 'MCP istemcisi';
        }

        // Brand names only with the brands' own (or the computer's own) redirect addresses.
        if (preg_match(self::RESERVED_NAME_PATTERN, $name) === 1 && $kind === 'extra') {
            throw new DeamonMcpOAuthException('invalid_client_metadata', 'client_name may not use a reserved product name for this redirect host.');
        }

        $net = self::networkOf($ip);
        $this->pruneUnused();
        $this->assertRegistrationCapacity($net, (string) $kind, self::skipsNetworkCap((string) $kind, $ip));

        $client = DeamonMcpClient::query()->create([
            'client_id' => 'dgwc_'.Str::random(40),
            'name' => $name,
            'redirect_uris' => array_values(array_unique($uris)),
            'registered_ip' => $ip !== null ? substr($ip, 0, 45) : null,
            'registered_net' => $net,
            'redirect_kind' => (string) $kind,
        ]);

        return [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp() ?? time(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => array_values(array_unique($grantTypes)),
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => self::SCOPE.' '.self::OFFLINE_SCOPE,
        ];
    }

    public static function isAcceptableRedirectUri(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > self::MAX_REDIRECT_URI_LENGTH || preg_match('/[\s\x00-\x1F\x7F]/', $uri)) {
            return false;
        }

        $parts = parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        if (isset($parts['fragment']) || str_contains($uri, '#') || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ($host !== '[::1]') {
            if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
                return false;
            }
            if (function_exists('idn_to_ascii') && idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) !== $host) {
                return false;
            }
        }

        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * chatgpt | claude | loopback | extra, or null when the URI may not be used.
     */
    public static function redirectKind(string $uri): ?string
    {
        if (! self::isAcceptableRedirectUri($uri)) {
            return null;
        }

        $known = self::KNOWN_REDIRECT_URIS[$uri] ?? null;
        if ($known !== null) {
            return strtolower($known);
        }

        if (preg_match(self::CHATGPT_CALLBACK_PATTERN, $uri) === 1) {
            return 'chatgpt';
        }

        if (self::isLoopbackRedirect($uri)) {
            return 'loopback';
        }

        return in_array($uri, DeamonMcpSetting::current()->extraRedirectUris(), true) ? 'extra' : null;
    }

    public static function isLoopbackRedirect(string $redirectUri): bool
    {
        $parts = parse_url($redirectUri);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && in_array(strtolower((string) ($parts['host'] ?? '')), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** ChatGPT and Claude's own redirect URIs. */
    public static function isTrustedRedirect(string $redirectUri): bool
    {
        return in_array(self::redirectKind($redirectUri), ['chatgpt', 'claude'], true);
    }

    /**
     * Who is asking, for the authorize page: always from the redirect URI, never from the
     * client's self-chosen name.
     */
    public static function requesterLabel(string $redirectUri): string
    {
        return match (self::redirectKind($redirectUri)) {
            'chatgpt' => 'ChatGPT',
            'claude' => 'Claude',
            'loopback' => __('deamon_mcp.public.local_app'),
            default => (string) parse_url($redirectUri, PHP_URL_HOST),
        };
    }

    /**
     * Network of an address for rate caps: IPv4 /24, IPv6 /64.
     */
    public static function networkOf(?string $ip): ?string
    {
        $packed = is_string($ip) ? @inet_pton($ip) : false;
        if (! is_string($packed)) {
            return null;
        }

        return strlen($packed) === 4
            ? implode('.', array_slice(explode('.', (string) inet_ntop($packed)), 0, 3)).'.0/24'
            : bin2hex(substr($packed, 0, 8)).'/64';
    }

    // ---------------------------------------------------------------------
    // Authorization request
    // ---------------------------------------------------------------------

    public function findClient(mixed $clientId): ?DeamonMcpClient
    {
        if (! is_string($clientId) || $clientId === '' || strlen($clientId) > 64) {
            return null;
        }

        return DeamonMcpClient::query()->where('client_id', $clientId)->first();
    }

    /**
     * Client and redirect URI. Errors here are shown on a page, never redirected (open redirect).
     *
     * @param  array<string, mixed>  $params
     * @return array{0: DeamonMcpClient, 1: string}
     */
    public function resolveClientAndRedirect(array $params): array
    {
        $client = $this->findClient($params['client_id'] ?? null);
        if (! $client instanceof DeamonMcpClient) {
            throw new DeamonMcpOAuthException('invalid_client', __('deamon_mcp.public.unknown_client'));
        }

        $redirect = $params['redirect_uri'] ?? null;
        if (! is_string($redirect) || ! $client->allowsRedirectUri($redirect) || self::redirectKind($redirect) === null) {
            throw new DeamonMcpOAuthException('invalid_request', __('deamon_mcp.public.redirect_mismatch'));
        }

        return [$client, $redirect];
    }

    /**
     * The rest of the request; errors go back to the client (error + state + iss).
     *
     * @param  array<string, mixed>  $params
     * @return array{state: ?string, code_challenge: string, scope: string, resource: ?string}
     */
    public function validateAuthorizationParams(array $params): array
    {
        if (($params['response_type'] ?? null) !== 'code') {
            throw new DeamonMcpOAuthException('unsupported_response_type', 'response_type must be "code".');
        }

        $challenge = $params['code_challenge'] ?? null;
        if (! is_string($challenge) || ! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)) {
            throw new DeamonMcpOAuthException('invalid_request', 'PKCE code_challenge is required.');
        }

        if (($params['code_challenge_method'] ?? null) !== 'S256') {
            throw new DeamonMcpOAuthException('invalid_request', 'code_challenge_method must be S256.');
        }

        $state = $params['state'] ?? null;
        if ($state !== null && (! is_string($state) || strlen($state) > 1000)) {
            throw new DeamonMcpOAuthException('invalid_request', 'Invalid state.');
        }

        return [
            'state' => $state,
            'code_challenge' => $challenge,
            'scope' => $this->grantedScope($params['scope'] ?? null),
            'resource' => $this->validateResource($params['resource'] ?? null),
        ];
    }

    /**
     * @param  array{state: ?string, code_challenge: string, scope: string, resource: ?string}  $params
     */
    public function createPending(DeamonMcpClient $client, string $redirectUri, array $params, string $sessionId): DeamonMcpAuthorization
    {
        DeamonMcpAuthorization::query()->where('expires_at', '<', now()->subDay())->limit(500)->delete();

        return DeamonMcpAuthorization::query()->create([
            'deamon_mcp_client_id' => $client->id,
            'redirect_uri' => $redirectUri,
            'client_state' => $params['state'],
            'code_challenge' => $params['code_challenge'],
            'scope' => $params['scope'],
            'resource' => $params['resource'],
            'session_hash' => self::hash($sessionId),
            'expires_at' => now()->addMinutes(self::PENDING_TTL_MINUTES),
        ]);
    }

    public function issueCode(DeamonMcpAuthorization $authorization, DeamonMcpConnection $connection): string
    {
        $plaintext = Str::random(64);

        $authorization->forceFill([
            'code_hash' => self::hash($plaintext),
            'code_expires_at' => now()->addSeconds(self::CODE_TTL_SECONDS),
            'deamon_mcp_connection_id' => $connection->id,
            'site_code_verifier' => null,
            'site_state_hash' => null,
        ])->save();

        $authorization->client?->forceFill(['last_used_at' => now()])->saveQuietly();

        return $plaintext;
    }

    /**
     * @param  array<string, string|null>  $extra
     */
    public static function redirectWith(string $redirectUri, array $extra): string
    {
        $query = array_filter($extra + ['iss' => DeamonMcpUrls::issuer()], fn ($v) => $v !== null);

        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    // ---------------------------------------------------------------------
    // Token endpoint
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function exchangeCode(array $input): array
    {
        $client = $this->clientFromTokenRequest($input);

        $code = $input['code'] ?? null;
        $verifier = $input['code_verifier'] ?? null;
        $redirect = $input['redirect_uri'] ?? null;

        if (! is_string($code) || $code === '' || strlen($code) > 256) {
            throw new DeamonMcpOAuthException('invalid_request', 'code is required.');
        }

        if (! is_string($verifier) || ! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            throw new DeamonMcpOAuthException('invalid_request', 'A valid code_verifier is required.');
        }

        if (! is_string($redirect) || $redirect === '') {
            throw new DeamonMcpOAuthException('invalid_request', 'redirect_uri is required.');
        }

        $record = DeamonMcpAuthorization::query()->where('code_hash', self::hash($code))->first();
        if (! $record instanceof DeamonMcpAuthorization || (int) $record->deamon_mcp_client_id !== (int) $client->id) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Invalid authorization code.');
        }

        if ($record->code_used_at !== null) {
            // RFC 6749 §4.1.2: a replayed code revokes what it produced.
            $this->revokeConnectionOf($record, 'code_reuse');

            throw new DeamonMcpOAuthException('invalid_grant', 'Authorization code was already used.');
        }

        // Cheap checks first; the code is burnt (atomically) only when they all pass.
        if ($record->code_expires_at === null || $record->code_expires_at->isPast()) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Authorization code expired.');
        }

        if (! hash_equals($record->redirect_uri, $redirect)) {
            throw new DeamonMcpOAuthException('invalid_grant', 'redirect_uri does not match the authorization request.');
        }

        $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (! hash_equals($record->code_challenge, $expected)) {
            throw new DeamonMcpOAuthException('invalid_grant', 'PKCE verification failed.');
        }

        $resource = $this->validateResource($input['resource'] ?? null);
        if ($resource !== null && $record->resource !== null && $resource !== $record->resource) {
            throw new DeamonMcpOAuthException('invalid_target', 'resource does not match the authorization request.');
        }

        $claimed = DeamonMcpAuthorization::query()->whereKey($record->id)->whereNull('code_used_at')->update(['code_used_at' => now()]);
        if ($claimed !== 1) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Authorization code was already used.');
        }

        $connection = $record->connection;
        if (! $connection instanceof DeamonMcpConnection || ! $connection->isActive()) {
            throw new DeamonMcpOAuthException('invalid_grant', 'The site connection is no longer active.');
        }

        $client->forceFill(['last_used_at' => now()])->saveQuietly();

        return DB::transaction(fn (): array => $this->issueTokens($connection, $client, $record->scope)[0]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function refresh(array $input): array
    {
        $client = $this->clientFromTokenRequest($input);
        $plaintext = $input['refresh_token'] ?? null;

        if (! is_string($plaintext) || ! str_starts_with($plaintext, self::REFRESH_PREFIX) || strlen($plaintext) > 128) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Invalid refresh token.');
        }

        $record = DeamonMcpRefreshToken::query()->where('token_hash', self::hash($plaintext))->first();
        if (! $record instanceof DeamonMcpRefreshToken || (int) $record->deamon_mcp_client_id !== (int) $client->id) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Invalid refresh token.');
        }

        if ($record->revoked_at !== null) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Refresh token was revoked.');
        }

        $graceRetry = false;
        if ($record->used_at !== null) {
            if (! $this->claimGraceRetry($record)) {
                $connection = $record->connection;
                if ($connection instanceof DeamonMcpConnection) {
                    $this->connections->revoke($connection, 'refresh_reuse');
                }

                throw new DeamonMcpOAuthException('invalid_grant', 'Refresh token was already used; the connection has been revoked.');
            }

            $graceRetry = true;
        }

        if ($record->expires_at->isPast()) {
            throw new DeamonMcpOAuthException('invalid_grant', 'Refresh token expired.');
        }

        $connection = $record->connection;
        if (! $connection instanceof DeamonMcpConnection || ! $connection->isActive()) {
            throw new DeamonMcpOAuthException('invalid_grant', 'The connection was revoked.');
        }

        $scope = $record->scope;
        if (isset($input['scope']) && is_string($input['scope']) && $input['scope'] !== '') {
            if (array_diff(array_filter(explode(' ', $input['scope'])), explode(' ', $scope)) !== []) {
                throw new DeamonMcpOAuthException('invalid_scope', 'Requested scope exceeds the original grant.');
            }
        }

        if (! $graceRetry) {
            $claimed = DeamonMcpRefreshToken::query()->whereKey($record->id)->whereNull('used_at')->whereNull('revoked_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            if ($claimed !== 1) {
                throw new DeamonMcpOAuthException('invalid_grant', 'Refresh token was already used.');
            }
        }

        $client->forceFill(['last_used_at' => now()])->saveQuietly();

        return DB::transaction(function () use ($connection, $client, $scope, $record): array {
            [$answer, $successorId] = $this->issueTokens($connection, $client, $scope);
            $record->forceFill(['rotated_to_id' => $successorId])->saveQuietly();

            return $answer;
        });
    }

    /**
     * RFC 7009: the client revokes its access or refresh token (whole connection). Unknown token: 200.
     *
     * @param  array<string, mixed>  $input
     */
    public function revoke(array $input): void
    {
        $client = $this->clientFromTokenRequest($input);
        $plaintext = $input['token'] ?? null;

        if (! is_string($plaintext) || $plaintext === '' || strlen($plaintext) > 128) {
            throw new DeamonMcpOAuthException('invalid_request', 'token is required.');
        }

        $hash = self::hash($plaintext);
        $connection = null;

        if (str_starts_with($plaintext, self::REFRESH_PREFIX)) {
            $refresh = DeamonMcpRefreshToken::query()->where('token_hash', $hash)->first();
            if ($refresh instanceof DeamonMcpRefreshToken && (int) $refresh->deamon_mcp_client_id === (int) $client->id) {
                $connection = $refresh->connection;
            }
        } else {
            $connection = DeamonMcpConnection::query()->where('access_token_hash', $hash)
                ->where('deamon_mcp_client_id', $client->id)->first();
        }

        if ($connection instanceof DeamonMcpConnection) {
            $this->connections->revoke($connection, 'client_revoked');
        }
    }

    /**
     * The active connection behind a Plane access token, or null.
     */
    public function connectionForAccessToken(string $plaintext): ?DeamonMcpConnection
    {
        if (! str_starts_with($plaintext, self::ACCESS_PREFIX) || strlen($plaintext) > 128) {
            return null;
        }

        $connection = DeamonMcpConnection::query()->where('access_token_hash', self::hash($plaintext))->first();
        if (! $connection instanceof DeamonMcpConnection || ! $connection->isActive()
            || $connection->access_expires_at === null || $connection->access_expires_at->isPast()) {
            return null;
        }

        return $connection;
    }

    public static function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    // ---------------------------------------------------------------------

    /**
     * New access token on the connection row (the old one stops at once) + a new refresh token.
     *
     * @return array{0: array<string, mixed>, 1: int} [token answer, refresh row id]
     */
    private function issueTokens(DeamonMcpConnection $connection, DeamonMcpClient $client, string $scope): array
    {
        $access = self::ACCESS_PREFIX.Str::random(48);
        $connection->forceFill([
            'access_token_hash' => self::hash($access),
            'access_expires_at' => now()->addSeconds(self::ACCESS_TTL_SECONDS),
        ])->save();

        $refresh = self::REFRESH_PREFIX.Str::random(48);
        $row = DeamonMcpRefreshToken::query()->create([
            'token_hash' => self::hash($refresh),
            'deamon_mcp_connection_id' => $connection->id,
            'deamon_mcp_client_id' => $client->id,
            'scope' => $scope,
            'expires_at' => now()->addDays(self::REFRESH_TTL_DAYS),
        ]);

        return [[
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL_SECONDS,
            'refresh_token' => $refresh,
            'scope' => $scope,
        ], (int) $row->id];
    }

    private function revokeConnectionOf(DeamonMcpAuthorization $record, string $reason): void
    {
        $connection = $record->connection;
        if ($connection instanceof DeamonMcpConnection) {
            $this->connections->revoke($connection, $reason);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function clientFromTokenRequest(array $input): DeamonMcpClient
    {
        $client = $this->findClient($input['client_id'] ?? null);
        if (! $client instanceof DeamonMcpClient) {
            throw new DeamonMcpOAuthException('invalid_client', 'Unknown client.', 401);
        }

        return $client;
    }

    private function validateResource(mixed $resource): ?string
    {
        if ($resource === null || $resource === '') {
            return null;
        }

        if (! is_string($resource) || rtrim($resource, '/') !== DeamonMcpUrls::resource()) {
            throw new DeamonMcpOAuthException('invalid_target', 'resource must be '.DeamonMcpUrls::resource());
        }

        return DeamonMcpUrls::resource();
    }

    private function grantedScope(mixed $requested): string
    {
        $parts = is_string($requested) ? array_filter(explode(' ', $requested)) : [];

        return in_array(self::OFFLINE_SCOPE, $parts, true) ? self::SCOPE.' '.self::OFFLINE_SCOPE : self::SCOPE;
    }

    private function claimGraceRetry(DeamonMcpRefreshToken $record): bool
    {
        if ($record->used_at === null
            || $record->rotated_to_id === null
            || $record->used_at->lt(now()->subSeconds(self::REFRESH_REUSE_GRACE_SECONDS))) {
            return false;
        }

        return DeamonMcpRefreshToken::query()
            ->whereKey($record->rotated_to_id)
            ->where('deamon_mcp_connection_id', $record->deamon_mcp_connection_id)
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]) === 1;
    }

    private function pruneUnused(): void
    {
        DeamonMcpClient::query()
            ->whereNull('last_used_at')
            ->where('created_at', '<', now()->subMinutes(self::UNUSED_CLIENT_TTL_MINUTES))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('deamon_mcp_connections')->whereColumn('deamon_mcp_connections.deamon_mcp_client_id', 'deamon_mcp_clients.id'))
            ->limit(200)
            ->delete();
    }

    private static function cleanName(string $name): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return '';
        }

        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return Str::limit($name, 100, '');
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function assertStringList(array $values, string $field): void
    {
        if (! array_is_list($values)) {
            throw new DeamonMcpOAuthException('invalid_client_metadata', $field.' must be a list of strings.');
        }

        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new DeamonMcpOAuthException('invalid_client_metadata', $field.' must be a list of strings.');
            }
        }
    }

    /**
     * True for a Claude registration coming from Anthropic's own egress (IPv4 only).
     */
    public static function skipsNetworkCap(string $kind, ?string $ip): bool
    {
        if ($kind !== 'claude' || $ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, self::ANTHROPIC_EGRESS_RANGES);
    }

    private function assertRegistrationCapacity(?string $net, string $kind, bool $skipNetworkCap = false): void
    {
        $unused = DeamonMcpClient::query()->whereNull('last_used_at');

        if (! $skipNetworkCap && $net !== null && (clone $unused)->where('registered_net', $net)->where('created_at', '>', now()->subDay())->count() >= self::MAX_UNUSED_CLIENTS_PER_NET_PER_DAY) {
            throw new DeamonMcpOAuthException('too_many_registrations', 'Too many unused client registrations from this network; try again later.', 429);
        }

        if ((clone $unused)->where('redirect_kind', $kind)->count() >= (self::MAX_UNUSED_CLIENTS_PER_KIND[$kind] ?? 50)) {
            throw new DeamonMcpOAuthException('too_many_registrations', 'Too many pending client registrations; try again later.', 429);
        }
    }
}
