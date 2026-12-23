<?php

namespace App\Services\InstagramLive;

use App\Models\InstagramLiveSetting;
use App\Support\PublicAppUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Facebook Login and the few Graph API calls behind it.
 * https://developers.facebook.com/docs/facebook-login/guides/advanced/manual-flow
 * https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/live_media
 */
final class FacebookGraph
{
    /** The least the live_media edge works with; pages_show_list lists the pages to pick from. */
    public const SCOPES = ['instagram_basic', 'pages_show_list', 'pages_read_engagement'];

    private const VERSION = 'v27.0';

    private const GRAPH = 'https://graph.facebook.com/'.self::VERSION;

    private const TIMEOUT = 10;

    /** Pages of 100 Facebook pages each. */
    private const MAX_PAGES = 5;

    /** App, user, page and Instagram rate limits. */
    private const RATE_LIMITS = [4, 17, 32, 613, 80001, 80002];

    private const APP_PAUSE_KEY = 'instagram-live:app-paused-until';

    private const RATE_PAUSE_SECONDS = 900;

    public static function redirectUri(): string
    {
        return PublicAppUrl::forAgents().'/instagram-live/callback';
    }

    public function loginUrl(string $state): string
    {
        return 'https://www.facebook.com/'.self::VERSION.'/dialog/oauth?'.http_build_query([
            'client_id' => $this->settings()->app_id,
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => implode(',', self::SCOPES),
            // Asks again for a permission the person once declined.
            'auth_type' => 'rerequest',
            'state' => $state,
        ]);
    }

    /**
     * Code → short-lived → long-lived user token.
     *
     * @return array{token: string, expires_at: Carbon|null}
     */
    public function exchangeCode(string $code): array
    {
        $app = ['client_id' => $this->settings()->app_id, 'client_secret' => $this->settings()->app_secret];
        $short = $this->token($app + ['redirect_uri' => self::redirectUri(), 'code' => $code]);
        $long = $this->token($app + ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short['access_token']]);
        $seconds = (int) ($long['expires_in'] ?? 0);

        return ['token' => $long['access_token'], 'expires_at' => $seconds > 0 ? now()->addSeconds($seconds) : null];
    }

    public function hasAllScopes(string $token): bool
    {
        $granted = [];
        foreach ($this->rows($this->call('GET', '/me/permissions', $token)) as $row) {
            if (($row['status'] ?? null) === 'granted') {
                $granted[] = $row['permission'] ?? null;
            }
        }

        return array_diff(self::SCOPES, $granted) === [];
    }

    public function userId(string $token): string
    {
        return self::id($this->call('GET', '/me', $token, ['fields' => 'id'])['id'] ?? null) ?? throw InstagramLiveException::unavailable();
    }

    /**
     * Instagram professional accounts linked to the pages the person manages.
     *
     * @return list<array{page_id: string, ig_user_id: string, username: string, page_name: string, token: string}>
     */
    public function accounts(string $token): array
    {
        $accounts = [];
        $after = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->call('GET', '/me/accounts', $token, array_filter([
                'fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 100, 'after' => $after,
            ]));
            foreach ($this->rows($answer) as $row) {
                $pageId = self::id($row['id'] ?? null);
                $igUserId = self::id($row['instagram_business_account']['id'] ?? null);
                $pageToken = $row['access_token'] ?? null;
                if ($pageId !== null && $igUserId !== null && is_string($pageToken) && $pageToken !== '') {
                    $accounts[] = [
                        'page_id' => $pageId,
                        'ig_user_id' => $igUserId,
                        'username' => self::text($row['instagram_business_account']['username'] ?? null),
                        'page_name' => self::text($row['name'] ?? null),
                        'token' => $pageToken,
                    ];
                }
            }
            $after = isset($answer['paging']['next']) ? ($answer['paging']['cursors']['after'] ?? null) : null;
            if (! is_string($after)) {
                break;
            }
        }

        return $accounts;
    }

    /**
     * The live video being broadcast right now; the edge lists nothing else.
     *
     * @return array{id: string, started_at: string|null}|null
     */
    public function liveNow(string $igUserId, string $token): ?array
    {
        $live = null;
        foreach ($this->rows($this->call('GET', '/'.$igUserId.'/live_media', $token, ['fields' => 'id,media_product_type,timestamp'])) as $row) {
            $id = self::id($row['id'] ?? null);
            if ($id === null || ($row['media_product_type'] ?? 'LIVE') !== 'LIVE') {
                continue;
            }
            $timestamp = $row['timestamp'] ?? null;
            $startedAt = is_string($timestamp) ? rescue(static fn (): string => Carbon::parse($timestamp)->utc()->toIso8601String(), null, false) : null;
            if ($live === null || ($startedAt !== null && $startedAt > (string) $live['started_at'])) {
                $live = ['id' => $id, 'started_at' => $startedAt];
            }
        }

        return $live;
    }

    /** Takes the app out of the person's Facebook settings. */
    public function revoke(string $fbUserId): void
    {
        $settings = $this->settings();
        $this->call('DELETE', '/'.$fbUserId.'/permissions', $settings->app_id.'|'.$settings->app_secret, proof: false);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{access_token: string, expires_in?: mixed}
     */
    private function token(array $query): array
    {
        $answer = $this->read('oauth', fn (): Response => Http::timeout(self::TIMEOUT)->acceptJson()->get(self::GRAPH.'/oauth/access_token', $query));
        $token = $answer['access_token'] ?? null;

        return is_string($token) && $token !== '' ? $answer : throw InstagramLiveException::unavailable();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, #[\SensitiveParameter] string $token, array $query = [], bool $proof = true): array
    {
        if ($proof) {
            $query['appsecret_proof'] = hash_hmac('sha256', $token, (string) $this->settings()->app_secret);
        }

        // The token travels as a header: addresses end up in exception messages and proxy logs.
        return $this->read(basename($path), fn (): Response => Http::timeout(self::TIMEOUT)->acceptJson()->withToken($token)
            ->send($method, self::GRAPH.$path, ['query' => $query]));
    }

    /**
     * @param  callable(): Response  $send
     * @return array<string, mixed>
     */
    private function read(string $call, callable $send): array
    {
        $pausedUntil = (int) Cache::get(self::APP_PAUSE_KEY, 0);
        if ($pausedUntil > now()->getTimestamp()) {
            throw new InstagramLiveException('rate_limited', 429, $pausedUntil - now()->getTimestamp());
        }

        try {
            $response = $send();
        } catch (ConnectionException) {
            // Its message holds the address, and the token exchange has the app secret in it.
            Log::warning('instagram_live.meta_failed', ['call' => $call, 'status' => null, 'code' => null]);

            throw InstagramLiveException::unavailable();
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if ($response->successful() && ! isset($json['error'])) {
            return $json;
        }

        $code = (int) ($json['error']['code'] ?? 0);
        $subcode = (int) ($json['error']['error_subcode'] ?? 0);
        Log::warning('instagram_live.meta_failed', ['call' => $call, 'status' => $response->status(), 'code' => $code, 'subcode' => $subcode]);

        if ($response->status() === 429 || in_array($code, self::RATE_LIMITS, true)) {
            if ($code === 4) {
                Cache::put(self::APP_PAUSE_KEY, now()->getTimestamp() + self::RATE_PAUSE_SECONDS, self::RATE_PAUSE_SECONDS);
            }

            throw new InstagramLiveException('rate_limited', 429, self::RATE_PAUSE_SECONDS);
        }

        // 190: token over or taken back. 10, 200-299: permission missing. 100/33: account or page not reachable with it.
        throw $code === 190 || $code === 10 || ($code >= 200 && $code <= 299) || ($code === 100 && $subcode === 33)
            ? InstagramLiveException::lost()
            : InstagramLiveException::unavailable();
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>>
     */
    private function rows(array $answer): array
    {
        return array_values(array_filter(is_array($answer['data'] ?? null) ? $answer['data'] : [], is_array(...)));
    }

    private static function id(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/^\d{1,64}$/D', (string) $value) === 1 ? (string) $value : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 120) : '';
    }

    private function settings(): InstagramLiveSetting
    {
        $settings = InstagramLiveSetting::current();

        return $settings->isReady() ? $settings : throw InstagramLiveException::notConfigured();
    }
}
