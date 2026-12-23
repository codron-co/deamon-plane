<?php

namespace App\Services\Push;

use App\Enums\SiteStatus;
use App\Models\PushDailyCount;
use App\Models\PushGatewaySetting;
use App\Models\PushRequest;
use App\Models\Site;
use App\Models\SiteMobileApp;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The gate between the sites and Apple / Google (docs/modules/push-gateway.md). Which app a site
 * may send to comes from Plane's own record only.
 */
final class PushGate
{
    /** Longer than a send call can take; after this a call without a result has died. */
    private const RUN_SECONDS = 60;

    private const KEEP_HOURS = 24;

    public function __construct(
        private readonly ApnsGateway $apns,
        private readonly FcmGateway $fcm,
    ) {}

    /**
     * @return array{ok: true, apps: array{ios: string|null, android: string|null}, ready: array{ios: array{production: bool, sandbox: bool}, android: array{production: bool}}, problems: array{ios: string|null, android: string|null}}
     *
     * @throws PushException
     */
    public function status(Site $site): array
    {
        $this->assertActive($site);
        $app = SiteMobileApp::forSite($site);
        $ios = ['production' => $this->problem($app, 'ios', 'production'), 'sandbox' => $this->problem($app, 'ios', 'sandbox')];
        $android = $this->problem($app, 'android', 'production');

        return [
            'ok' => true,
            'apps' => ['ios' => $app->appId('ios'), 'android' => $app->appId('android')],
            'ready' => [
                'ios' => ['production' => $ios['production'] === null, 'sandbox' => $ios['sandbox'] === null],
                'android' => ['production' => $android === null],
            ],
            'problems' => [
                'ios' => in_array(null, $ios, true) ? null : $ios['production'],
                'android' => $android,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>> rows of the answer
     *
     * @throws PushException
     */
    public function send(Site $site, PushSend $send): array
    {
        $this->assertActive($site);

        // A repeated call is answered before the other checks: its answer got lost, not its sending.
        $known = $this->known($site, $send);
        if ($known !== null) {
            return $known;
        }

        $app = SiteMobileApp::forSite($site);
        match ($app->appId($send->platform) === null ? 'app_not_registered' : $this->problem($app, $send->platform, $send->environment)) {
            null => null,
            'app_not_registered' => throw new PushException('app_not_registered', 403),
            'push_disabled' => throw new PushException('push_disabled', 403),
            default => throw new PushException('not_configured', 503),
        };

        $slots = $this->slots($site);
        try {
            $row = $this->claim($site, $send);
            if ($row === null) {
                // Another process was first with the same request id.
                return $this->known($site, $send) ?? throw new PushException('in_progress', 409);
            }

            $results = $this->deliver($app, $send);
            $rows = [];
            foreach ($send->devices as $index => $token) {
                $rows[] = $results[$token]->row($index);
            }

            return $this->finish($row, $rows, $send->platform);
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    /**
     * Every phone gets the message once, also when the site lists it twice.
     *
     * @return array<string, PushResult> token => result
     */
    private function deliver(SiteMobileApp $app, PushSend $send): array
    {
        $tokens = array_values(array_unique($send->devices));
        $usable = array_filter($tokens, $send->acceptsToken(...));
        $credential = $app->credential($send->platform, $send->environment);

        $results = match (true) {
            $usable === [] => [],
            $send->message->expiresAt <= now()->getTimestamp() => PushResult::all($usable, new PushResult(PushOutcome::Failed, 'Expired')),
            $send->platform === 'ios' && ($key = $credential?->apnsKey()) !== null => $this->apns->send($send->message, $key, (string) $app->appId('ios'), $send->environment, $usable),
            $send->platform === 'android' && ($account = $credential?->fcmAccount()) !== null => $this->fcm->send($send->message, $account, (string) $app->appId('android'), $usable),
            default => PushResult::all($usable, new PushResult(PushOutcome::Misconfigured, 'MissingCredentials')),
        };

        $byToken = [];
        foreach ($tokens as $index => $token) {
            $byToken[$token] = $results[$index] ?? new PushResult(PushOutcome::Failed, 'InvalidToken');
        }

        return $byToken;
    }

    /** Why a platform cannot send: push_disabled | not_configured | null. */
    private function problem(SiteMobileApp $app, string $platform, string $environment): ?string
    {
        if ($app->appId($platform) === null) {
            return 'not_configured';
        }
        if (! $app->push_enabled || PushGatewaySetting::current()->isPaused()) {
            return 'push_disabled';
        }
        $credential = $app->credential($platform, $environment);
        $usable = $platform === 'ios'
            ? $credential?->serves($environment) === true && $credential->apnsKey() !== null && ApnsGateway::supportsHttp2()
            : $credential?->fcmAccount() !== null;

        return $usable ? null : 'not_configured';
    }

    /**
     * A failed last deploy leaves the old container running, so such a site still sends.
     *
     * @throws PushException
     */
    private function assertActive(Site $site): void
    {
        if ($site->trashed() || ! in_array($site->status, [SiteStatus::Active, SiteStatus::Deploying, SiteStatus::Error], true)) {
            throw new PushException('site_inactive', 403);
        }
    }

    /**
     * The answer this request id already has.
     *
     * @return list<array<string, mixed>>|null
     *
     * @throws PushException
     */
    private function known(Site $site, PushSend $send): ?array
    {
        $row = PushRequest::query()->where('site_id', $site->id)->where('request_id', $send->requestId)->where('expires_at', '>', now())->first();
        if ($row === null) {
            return null;
        }
        if (! hash_equals($row->body_hash, $send->hash())) {
            throw new PushException('request_mismatch', 422);
        }
        if ($row->results !== null) {
            return $row->results;
        }
        if ($row->running_until->isFuture()) {
            throw new PushException('in_progress', 409);
        }

        // The process died while sending. Nobody knows who got the message, so it is not sent again.
        $interrupted = new PushResult(PushOutcome::Failed, 'Interrupted');

        return $this->finish($row, array_map($interrupted->row(...), range(0, $row->device_count - 1)), $send->platform);
    }

    private function claim(Site $site, PushSend $send): ?PushRequest
    {
        $key = ['site_id' => $site->id, 'request_id' => $send->requestId];
        PushRequest::query()->where($key)->where('expires_at', '<=', now())->delete();
        $created = PushRequest::query()->insertOrIgnore($key + [
            'body_hash' => $send->hash(),
            'device_count' => count($send->devices),
            'running_until' => now()->addSeconds(self::RUN_SECONDS),
            'expires_at' => now()->addHours(self::KEEP_HOURS),
            'created_at' => now(),
        ]);

        return $created === 1 ? PushRequest::query()->where($key)->firstOrFail() : null;
    }

    /**
     * Stores the answer once; whoever comes second returns the stored one.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function finish(PushRequest $row, array $rows, string $platform): array
    {
        $stored = PushRequest::query()->whereKey($row->id)->whereNull('results')->update(['results' => json_encode($rows), 'running_until' => null]);
        if ($stored === 0) {
            return $row->refresh()->results ?? $rows;
        }

        $groups = [];
        foreach ($rows as $result) {
            $group = $result['status'].'|'.$result['reason'];
            $groups[$group] ??= ['status' => $result['status'], 'reason' => $result['reason'], 'total' => 0];
            $groups[$group]['total']++;
        }
        try {
            PushDailyCount::add((string) $row->site_id, $platform, $groups);
        } catch (Throwable $exception) {
            // The messages are out; a missing count must not hide the answer.
            report($exception);
        }

        return $rows;
    }

    /**
     * A call may hold a PHP process for some 20 seconds while Apple or Google is slow. Only a few
     * at a time, so the panel and the other site APIs always have processes left, and never all of
     * them for one site.
     *
     * @return list<Lock>
     *
     * @throws PushException
     */
    private function slots(Site $site): array
    {
        $own = $this->freeSlot('push:slot:site:'.$site->id.':', (int) config('ops.push.concurrent_sends_per_site', 2));
        $shared = $own === null ? null : $this->freeSlot('push:slot:', (int) config('ops.push.concurrent_sends', 4));
        if ($own === null || $shared === null) {
            $own?->release();

            throw new PushException('rate_limited', 429, 5);
        }

        return [$own, $shared];
    }

    private function freeSlot(string $prefix, int $count): ?Lock
    {
        for ($i = 0; $i < max(1, $count); $i++) {
            $lock = Cache::lock($prefix.$i, self::RUN_SECONDS);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
