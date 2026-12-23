<?php

namespace App\Services\InstagramLive;

use App\Models\InstagramLiveConnection;
use App\Models\InstagramLiveSetting;
use App\Models\Site;
use App\Services\Instagram\InstagramConnectLink;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** What a site may ask about its own Instagram live connection (docs/modules/instagram-live.md). */
final class InstagramLive
{
    public const LINK_SECONDS = 600;

    /** Shorter than the two minutes between two questions of a site. */
    private const ANSWER_SECONDS = 60;

    public function __construct(private readonly FacebookGraph $graph, private readonly InstagramConnectLink $links) {}

    /** Why the site cannot use the feature yet; null when it can. */
    public function blocked(Site $site): ?string
    {
        $settings = InstagramLiveSetting::current();

        return match (true) {
            ! $settings->isReady() => 'not_configured',
            $settings->open_to_all, InstagramLiveConnection::forSite($site)->allowed_at !== null => null,
            default => 'not_allowed',
        };
    }

    /** @return array{ok: true, ready: bool, reason: string|null, connection: string, username: string|null} */
    public function status(Site $site): array
    {
        $reason = $this->blocked($site);
        $connection = InstagramLiveConnection::forSite($site);

        return ['ok' => true, 'ready' => $reason === null, 'reason' => $reason, 'connection' => $connection->state, 'username' => $connection->username];
    }

    /** One-time address the site's admin opens in the browser. */
    public function connectUrl(Site $site, string $return): string
    {
        $this->assertOpen($site);
        try {
            $this->links->assertReturnBelongsToSite($site, $return);
        } catch (RuntimeException) {
            throw new InstagramLiveException('invalid', 422);
        }

        $ticket = bin2hex(random_bytes(24));
        Cache::put(self::ticketKey($ticket), ['site_id' => (string) $site->id, 'return' => $return], self::LINK_SECONDS);

        return route('instagram-live.connect', ['ticket' => $ticket]);
    }

    /** @return array{site: Site, return: string}|null */
    public function redeem(string $ticket): ?array
    {
        $stored = Cache::pull(self::ticketKey($ticket));
        $site = is_array($stored) ? Site::query()->find($stored['site_id']) : null;

        return $site instanceof Site && $this->blocked($site) === null ? ['site' => $site, 'return' => (string) $stored['return']] : null;
    }

    /** @return array{id: string, started_at: string|null}|null */
    public function live(Site $site): ?array
    {
        $this->assertOpen($site);
        $connection = InstagramLiveConnection::forSite($site);
        if ($connection->state === InstagramLiveConnection::LOST) {
            throw InstagramLiveException::lost();
        }
        if ($connection->state !== InstagramLiveConnection::CONNECTED) {
            throw new InstagramLiveException('not_connected', 409);
        }

        $key = self::answerKey($site);
        $answer = Cache::get($key);
        if (! is_array($answer)) {
            $answer = $this->ask($connection);
            Cache::put($key, $answer, self::ANSWER_SECONDS);
        }
        if (isset($answer['error'])) {
            throw new InstagramLiveException(...$answer['error']);
        }

        return $answer['live'];
    }

    /**
     * Keeps the page's token: it reaches one page and has no fixed end. The reference of the edge names
     * only the user token, so that one (60 days) is used when Meta refuses the page's.
     *
     * @param  array{page_id: string, ig_user_id: string, username: string, page_name: string, token: string}  $account
     * @param  array{token: string, expires_at: string|null, fb_user_id: string}  $person
     */
    public function connect(Site $site, array $account, array $person): void
    {
        $this->assertOpen($site);
        $token = $account['token'];
        $expiresAt = null;
        try {
            $this->graph->liveNow($account['ig_user_id'], $token);
        } catch (InstagramLiveException $exception) {
            if ($exception->error !== 'connection_lost') {
                throw $exception;
            }
            $token = $person['token'];
            $expiresAt = $person['expires_at'];
            $this->graph->liveNow($account['ig_user_id'], $token);
        }

        $connection = InstagramLiveConnection::forSite($site);
        $connection->clear();
        $connection->forceFill([
            'state' => InstagramLiveConnection::CONNECTED,
            'page_id' => $account['page_id'],
            'ig_user_id' => $account['ig_user_id'],
            'username' => $account['username'] !== '' ? $account['username'] : null,
            'fb_user_id' => $person['fb_user_id'],
            'access_token' => $token,
            'token_expires_at' => $expiresAt,
            'connected_at' => now(),
        ])->save();
        Cache::forget(self::answerKey($site));
    }

    public function disconnect(Site $site): void
    {
        $connection = InstagramLiveConnection::forSite($site);
        if (! $connection->exists) {
            return;
        }
        $person = $connection->fb_user_id;
        $wasUsed = $connection->state !== InstagramLiveConnection::NONE;
        $connection->clear();
        Cache::forget(self::answerKey($site));

        if ($wasUsed) {
            $site->auditLogs()->create(['actor_user_id' => null, 'action' => 'instagram_live.disconnected', 'before' => null, 'after' => null, 'ip' => null]);
        }
        // One person may have connected several sites: taking the app back would cut all of them.
        if ($person !== null && InstagramLiveConnection::query()->where('fb_user_id', $person)->doesntExist()) {
            try {
                $this->graph->revoke($person);
            } catch (InstagramLiveException) {
                // The token is deleted here either way.
            }
        }
    }

    /**
     * Meta says the person took the app back or wants their data deleted.
     *
     * @return list<string> ids of the sites that lost their connection
     */
    public function forgetPerson(string $fbUserId, string $reason): array
    {
        $sites = [];
        foreach (InstagramLiveConnection::query()->where('fb_user_id', $fbUserId)->get() as $connection) {
            $connection->clear(InstagramLiveConnection::LOST, $reason);
            Cache::forget('instagram-live:answer:'.$connection->site_id);
            $sites[] = (string) $connection->site_id;
        }

        return $sites;
    }

    /** @return array{live?: array{id: string, started_at: string|null}|null, error?: array{0: string, 1: int, 2: int|null}} */
    private function ask(InstagramLiveConnection $connection): array
    {
        try {
            $token = (string) $connection->access_token;
            if ($token === '' || $connection->token_expires_at?->isPast()) {
                throw InstagramLiveException::lost();
            }

            return ['live' => $this->graph->liveNow((string) $connection->ig_user_id, $token)];
        } catch (InstagramLiveException $exception) {
            if ($exception->error === 'connection_lost') {
                // Only the login that was refused: the admin may have connected again meanwhile.
                InstagramLiveConnection::query()->whereKey($connection->id)->where('state', InstagramLiveConnection::CONNECTED)
                    ->where('access_token', $connection->getRawOriginal('access_token'))
                    ->update(['state' => InstagramLiveConnection::LOST, 'access_token' => null, 'lost_at' => now(), 'lost_reason' => 'refused', 'updated_at' => now()]);
            }

            return ['error' => [$exception->error, $exception->status, $exception->retryAfter]];
        }
    }

    private function assertOpen(Site $site): void
    {
        match ($this->blocked($site)) {
            null => null,
            'not_configured' => throw InstagramLiveException::notConfigured(),
            default => throw new InstagramLiveException('not_allowed', 403),
        };
    }

    private static function answerKey(Site $site): string
    {
        return 'instagram-live:answer:'.$site->id;
    }

    private static function ticketKey(string $ticket): string
    {
        return 'instagram-live:link:'.hash('sha256', $ticket);
    }
}
