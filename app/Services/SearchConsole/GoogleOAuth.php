<?php

namespace App\Services\SearchConsole;

use App\Models\AuditLog;
use App\Models\SearchConsoleSetting;
use App\Support\PublicAppUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Authorization code flow and access tokens of Plane's Google account
 * (https://developers.google.com/identity/protocols/oauth2/web-server).
 */
final class GoogleOAuth
{
    /** Reading and submitting sitemaps. A connection from before 2026-12-27 has `webmasters.readonly`: it still reads. */
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /** Google will refuse these again until somebody changes the connection. */
    private const BREAKING = ['invalid_grant', 'invalid_client', 'unauthorized_client'];

    /** Renewed this long before the end, so a token never ends during a call. */
    private const EXPIRY_MARGIN_SECONDS = 120;

    public static function redirectUri(): string
    {
        return PublicAppUrl::forAgents().'/search-console/callback';
    }

    public function authorizeUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => SearchConsoleSetting::current()->client_id,
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            // openid email: only to show which account is connected.
            'scope' => self::SCOPE.' openid email',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /** Authorization code → stored connection. */
    public function connect(#[SensitiveParameter] string $code): SearchConsoleSetting
    {
        $settings = SearchConsoleSetting::current();
        if (! $settings->isConfigured()) {
            throw new GoogleOAuthException('not_configured');
        }

        $response = $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
        ], $settings);

        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new GoogleOAuthException(self::errorCode($response));
        }
        // The consent screen lets people leave a permission unticked.
        if (! in_array(self::SCOPE, explode(' ', (string) $response->json('scope')), true)) {
            throw new GoogleOAuthException('scope_missing');
        }
        if (! is_string($refresh) || $refresh === '') {
            throw new GoogleOAuthException('no_refresh_token');
        }

        $settings->clearConnection();
        $settings->forceFill([
            'refresh_token' => $refresh,
            'access_token' => $access,
            'access_token_expires_at' => now()->addSeconds((int) $response->json('expires_in')),
            'account_email' => self::email($response->json('id_token')),
            'connected_at' => now(),
        ])->save();

        return $settings;
    }

    /** Best effort at Google; Plane forgets the account either way. */
    public function disconnect(): void
    {
        $settings = SearchConsoleSetting::current();
        if (! $settings->hasConnection()) {
            return;
        }

        try {
            Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $settings->refresh_token]);
        } catch (ConnectionException) {
            // The token can still be removed in the Google account.
        }

        $settings->clearConnection();
        $settings->save();
    }

    /** @throws SearchConsoleException */
    public function accessToken(bool $renew = false): string
    {
        $settings = SearchConsoleSetting::current();
        if (! $settings->isConnected()) {
            throw SearchConsoleException::notConnected();
        }

        $expires = $settings->access_token_expires_at;
        $stored = $settings->access_token;
        if (! $renew && is_string($stored) && $stored !== '' && $expires !== null && $expires->gt(now()->addSeconds(self::EXPIRY_MARGIN_SECONDS))) {
            return $stored;
        }

        $refresh = (string) $settings->refresh_token;
        try {
            $response = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh], $settings);
        } catch (GoogleOAuthException $exception) {
            $this->fail($exception->getMessage(), $refresh);

            throw SearchConsoleException::google();
        }

        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            $error = self::errorCode($response);
            $this->fail($error, $refresh);

            throw in_array($error, self::BREAKING, true) ? SearchConsoleException::notConnected() : SearchConsoleException::google();
        }

        $this->onConnection($refresh, static function (SearchConsoleSetting $current) use ($access, $response): void {
            $current->forceFill([
                'access_token' => $access,
                'access_token_expires_at' => now()->addSeconds((int) $response->json('expires_in')),
            ])->save();
        });

        return $access;
    }

    /** Google refuses fresh tokens of this connection as well. */
    public function markRefused(): void
    {
        $this->fail('invalid_grant', (string) SearchConsoleSetting::current()->refresh_token);
    }

    /** Shown on the settings screen until a call works again. */
    public function recordError(string $code): void
    {
        $this->fail($code, (string) SearchConsoleSetting::current()->refresh_token);
    }

    public function clearError(): void
    {
        SearchConsoleSetting::query()->whereNull('broken_at')->whereNotNull('last_error')
            ->update(['last_error' => null, 'last_error_at' => null]);
    }

    private function fail(string $code, #[SensitiveParameter] string $refresh): void
    {
        $this->onConnection($refresh, static function (SearchConsoleSetting $current) use ($code): void {
            $breaks = in_array($code, self::BREAKING, true) && $current->broken_at === null;
            $before = $current->auditSnapshot();
            $current->forceFill([
                'last_error' => $code,
                'last_error_at' => now(),
                ...($breaks ? ['broken_at' => now(), 'access_token' => null, 'access_token_expires_at' => null] : []),
            ])->save();

            if ($breaks) {
                AuditLog::query()->create([
                    'action' => 'search_console.connection_failed',
                    'subject_type' => SearchConsoleSetting::class,
                    'subject_id' => $current->id,
                    'before' => $before,
                    'after' => ['error' => $code] + $current->auditSnapshot(),
                ]);
            }
        });
    }

    /**
     * Only while the connection the answer belongs to is still the stored one: somebody may
     * have disconnected or connected another account during the call.
     *
     * @param  callable(SearchConsoleSetting): void  $change
     */
    private function onConnection(#[SensitiveParameter] string $refresh, callable $change): void
    {
        DB::transaction(static function () use ($refresh, $change): void {
            $current = SearchConsoleSetting::query()->oldest('id')->lockForUpdate()->first();
            if ($refresh !== '' && $current instanceof SearchConsoleSetting && $current->hasConnection() && hash_equals((string) $current->refresh_token, $refresh)) {
                $change($current);
            }
        });
    }

    /**
     * @param  array<string, string>  $fields
     *
     * @throws GoogleOAuthException
     */
    private function token(#[SensitiveParameter] array $fields, SearchConsoleSetting $settings): Response
    {
        try {
            return Http::asForm()->acceptJson()->timeout(15)->connectTimeout(5)->post(self::TOKEN_URL, $fields + [
                'client_id' => (string) $settings->client_id,
                'client_secret' => (string) $settings->client_secret,
            ]);
        } catch (ConnectionException) {
            throw new GoogleOAuthException('unreachable');
        }
    }

    private static function errorCode(Response $response): string
    {
        $error = $response->json('error');

        return is_string($error) && preg_match('/\A[a-z_]{1,48}\z/', $error) === 1 ? $error : 'http_'.$response->status();
    }

    /** The id_token came straight from Google over TLS, so its signature needs no check; it is only shown. */
    private static function email(#[SensitiveParameter] mixed $idToken): ?string
    {
        $payload = is_string($idToken) ? (explode('.', $idToken)[1] ?? '') : '';
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        $email = is_array($claims) ? ($claims['email'] ?? null) : null;

        return is_string($email) && strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
