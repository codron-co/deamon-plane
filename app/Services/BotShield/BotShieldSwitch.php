<?php

namespace App\Services\BotShield;

use App\Jobs\PushBotShieldModeJob;
use App\Models\Site;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Fleet switch of the CMS bot shield: one site now, or every live site through the
 * queue. sites.bot_shield_mode is what Plane asked for last; a queued or retried
 * push reads it at send time, so an older request can never overwrite a newer one.
 */
final class BotShieldSwitch
{
    /** Longer than one push can take (agent timeout × retries), so a crashed worker frees it. */
    public const LOCK_SECONDS = 120;

    /** Plane never set a mode on this site. */
    public const NOT_SET = 'not_set';

    public const PENDING = 'pending';

    public const APPLIED = 'applied';

    public const FAILED = 'failed';

    public const UNSUPPORTED = 'cms_too_old';

    public const NO_AGENT_SECRET = 'no_agent_secret';

    /** Push errors the same body will hit again: the job does not retry them. */
    public const PERMANENT_ERRORS = ['cms_too_old', 'no_agent_secret', 'no_base_url', 'validation_failed'];

    public function __construct(private readonly BotShieldClient $client) {}

    public static function lockKey(Site $site): string
    {
        return 'bot-shield-push:'.$site->id;
    }

    /**
     * Sites a fleet change reaches: live ones (a deploy in progress is still live).
     *
     * @return Builder<Site>
     */
    public static function liveSites(): Builder
    {
        return Site::query()->whereIn('status', TrustedAgentIpState::liveStatuses())->orderBy('slug');
    }

    /**
     * Record the requested mode and push it now. Waits a moment for a push that is
     * already running; still busy after that = nothing recorded, nothing sent.
     */
    public function apply(Site $site, BotShieldMode $mode, int $waitSeconds = 5): BotShieldResult
    {
        $lock = Cache::lock(self::lockKey($site), self::LOCK_SECONDS);

        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException) {
            return BotShieldResult::failure(BotShieldResult::BUSY);
        }

        try {
            self::request([(string) $site->id], $mode);

            return $this->send($site, $mode, false);
        } finally {
            $lock->release();
        }
    }

    /**
     * Push the mode Plane asked for last (queue worker).
     *
     * @return BotShieldResult|null null = no mode was ever requested
     */
    public function pushRequested(Site $site): ?BotShieldResult
    {
        $lock = Cache::lock(self::lockKey($site), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return BotShieldResult::failure(BotShieldResult::BUSY);
        }

        try {
            // Read inside the lock: the latest request wins.
            $mode = BotShieldMode::tryFrom((string) Site::query()->whereKey($site->id)->value('bot_shield_mode'));

            return $mode === null ? null : $this->send($site, $mode, true);
        } finally {
            $lock->release();
        }
    }

    /**
     * Request a mode on every live site and queue one push per site, in small
     * spaced groups: the sites share one CPU-capped host.
     *
     * @return array{queued: list<string>, no_agent_secret: list<string>}
     */
    public function queueFleet(BotShieldMode $mode): array
    {
        [$sites, $skipped] = self::liveSites()->get()->partition(fn (Site $site): bool => $site->hasAgentSecret());
        self::request($sites->modelKeys(), $mode);

        foreach ($sites->values() as $index => $site) {
            $job = PushBotShieldModeJob::dispatch((string) $site->id);
            $delay = intdiv($index, self::batchSize()) * self::batchPauseSeconds();
            if ($delay > 0) {
                $job->delay(now()->addSeconds($delay));
            }
        }

        return [
            'queued' => $sites->pluck('slug')->values()->all(),
            'no_agent_secret' => $skipped->pluck('slug')->values()->all(),
        ];
    }

    public static function batchSize(): int
    {
        return max(1, (int) config('ops.bot_shield.batch_size', 5));
    }

    public static function batchPauseSeconds(): int
    {
        return max(0, (int) config('ops.bot_shield.batch_pause_seconds', 5));
    }

    /**
     * What Plane knows without calling the site.
     *
     * @return array{state: string, requested_mode: string|null, pushed_at: string|null, failed_at: string|null, error: string|null}
     */
    public static function stored(Site $site): array
    {
        $time = static fn (mixed $value): ?string => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : null;

        return [
            'state' => self::stateOf($site),
            'requested_mode' => $site->getAttribute('bot_shield_mode'),
            'pushed_at' => $time($site->getAttribute('bot_shield_pushed_at')),
            'failed_at' => $time($site->getAttribute('bot_shield_push_failed_at')),
            'error' => $site->getAttribute('bot_shield_push_error'),
        ];
    }

    /**
     * Fleet overview over live sites, from the stored outcome of each push.
     *
     * @return array{total: int, counts: array<string, int>, sites: list<array{slug: string, requested_mode: string|null, state: string, error: string|null}>}
     */
    public static function summary(): array
    {
        $counts = array_fill_keys([self::APPLIED, self::PENDING, self::FAILED, self::UNSUPPORTED, self::NO_AGENT_SECRET, self::NOT_SET], 0);
        $rows = [];
        foreach (self::liveSites()->get() as $site) {
            $stored = self::stored($site);
            $counts[$stored['state']]++;
            $rows[] = ['slug' => (string) $site->slug, 'requested_mode' => $stored['requested_mode'], 'state' => $stored['state'], 'error' => $stored['error']];
        }

        return ['total' => count($rows), 'counts' => $counts, 'sites' => $rows];
    }

    private static function stateOf(Site $site): string
    {
        return match (true) {
            ! $site->hasAgentSecret() => self::NO_AGENT_SECRET,
            $site->getAttribute('bot_shield_mode') === null => self::NOT_SET,
            $site->getAttribute('bot_shield_push_error') === BotShieldResult::UNSUPPORTED => self::UNSUPPORTED,
            $site->getAttribute('bot_shield_push_error') !== null => self::FAILED,
            $site->getAttribute('bot_shield_pushed_at') !== null => self::APPLIED,
            default => self::PENDING,
        };
    }

    /**
     * @param  array<int, string>  $siteIds
     */
    private static function request(array $siteIds, BotShieldMode $mode): void
    {
        // Base query: a requested push is not an operator edit of the site row.
        Site::query()->whereKey($siteIds)->toBase()->update([
            'bot_shield_mode' => $mode->value,
            'bot_shield_pushed_at' => null,
            'bot_shield_push_failed_at' => null,
            'bot_shield_push_error' => null,
        ]);
    }

    private function send(Site $site, BotShieldMode $mode, bool $retryConnection): BotShieldResult
    {
        $result = $this->client->set($site, $mode, $retryConnection);

        // Only while this mode is still the requested one: a fleet change that came in
        // meanwhile stays pending until its own job runs.
        Site::query()->whereKey($site->id)->where('bot_shield_mode', $mode->value)->toBase()->update($result->ok
            ? ['bot_shield_pushed_at' => now(), 'bot_shield_push_failed_at' => null, 'bot_shield_push_error' => null]
            : ['bot_shield_push_failed_at' => now(), 'bot_shield_push_error' => $result->error]);

        if ($result->failed()) {
            Log::warning('Bot shield push failed', ['site_id' => $site->id, 'site_slug' => $site->slug, 'mode' => $mode->value, 'reason' => $result->error]);
        }

        return $result;
    }
}
