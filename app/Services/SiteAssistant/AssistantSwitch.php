<?php

namespace App\Services\SiteAssistant;

use App\Jobs\PushSiteAssistantJob;
use App\Models\Site;
use App\Models\SiteAssistantSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * May the assistant work on a site: opened for that site, and not stopped for all. Plane decides first and
 * tells the site after; a site that cannot be reached runs out of keys in 15 minutes, because only Plane
 * can ask for new ones.
 */
final class AssistantSwitch
{
    private const LOCK_SECONDS = 60;

    /** Push errors that the same call will hit again. */
    private const PERMANENT_ERRORS = ['no_agent_secret', 'no_base_url', AssistantResult::NOT_THERE];

    public function __construct(private readonly AssistantClient $client) {}

    /** From the database, not from the model at hand: a worker that runs for minutes must see a stop. */
    public static function allows(Site $site): bool
    {
        return Site::query()->whereKey($site->id)->where('assistant_enabled', true)->exists()
            && ! SiteAssistantSetting::stopped();
    }

    public static function state(Site $site): AssistantState
    {
        $wanted = (bool) $site->assistant_enabled;
        $confirmed = $site->assistant_pushed_revision !== null && $site->assistant_pushed_revision >= $site->assistant_revision;
        $reported = $site->reportedSiteRequests();

        return match (true) {
            ! $site->hasAgentSecret() => AssistantState::NoAgent,
            // No health yet says nothing about the version.
            $reported === null && $site->reportedDeamonVersion() !== null => AssistantState::Unsupported,
            $reported !== null && ! $reported['module_enabled'] => AssistantState::ModuleOff,
            $wanted && SiteAssistantSetting::stopped() => AssistantState::Stopped,
            $confirmed => $wanted ? AssistantState::On : AssistantState::Off,
            $wanted => $site->assistant_push_error === null ? AssistantState::Opening : AssistantState::Failed,
            default => (int) $site->assistant_revision === 0 ? AssistantState::Off : AssistantState::Closing,
        };
    }

    /** Open or close one site and tell it now; what does not arrive is retried from the queue. */
    public function set(Site $site, bool $enabled): AssistantState
    {
        Site::query()->whereKey($site->id)->toBase()->update([
            'assistant_enabled' => $enabled,
            'assistant_revision' => DB::raw('assistant_revision + 1'),
            'assistant_push_error' => null,
            'assistant_misses' => 0,
            'assistant_retry_at' => null,
            ...($enabled ? [] : ['assistant_waiting_at' => null]),
        ]);
        if (! $this->push($site)) {
            PushSiteAssistantJob::dispatch((string) $site->id);
        }

        return self::state($site->refresh());
    }

    /**
     * Stop (or let go on) everywhere. Plane gives no key from this moment; every open site is told in its own
     * job, so one slow site does not hold up the others. The choice per site is kept.
     *
     * @return int sites that are told
     */
    public function stopAll(bool $stopped): int
    {
        SiteAssistantSetting::put($stopped);
        $ids = Site::query()->where('assistant_enabled', true)->pluck('id');
        Site::query()->whereKey($ids)->toBase()->update(['assistant_revision' => DB::raw('assistant_revision + 1'), 'assistant_push_error' => null]);
        // One job that cannot be queued must not keep the stop from the other sites; the health poll repairs it.
        $ids->each(static function (string $id): void {
            // Nothing returned: the job is queued when the pending dispatch goes away, inside the rescue.
            rescue(static function () use ($id): void {
                PushSiteAssistantJob::dispatch($id);
            });
        });

        return $ids->count();
    }

    /**
     * Send what Plane wants right now. True when there is nothing left to try: accepted, or an error that a
     * retry cannot fix.
     */
    public function push(Site $site): bool
    {
        $lock = Cache::lock('site-assistant-push:'.$site->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return false;
        }

        try {
            $site->refresh();
            $enabled = self::allows($site);
            $revision = max(1, (int) $site->assistant_revision);
            $result = $this->client->configure($site, $enabled, $revision);
            if ($result->error === 'stale_revision') {
                // Plane's counter is behind (restored backup): go past the site's.
                $revision = (int) ($result->data['revision'] ?? $revision) + 1;
                Site::query()->whereKey($site->id)->where('assistant_revision', '<', $revision)->toBase()->update(['assistant_revision' => $revision]);
                $result = $this->client->configure($site, $enabled, $revision);
            }
            $error = $result->ok && $result->data['enabled'] !== $enabled ? 'not_applied' : $result->error;
            // Nothing to close on a site without the endpoint: its keys do not work either.
            $closedAnyway = ! $enabled && $error === AssistantResult::NOT_THERE;

            Site::query()->whereKey($site->id)->toBase()->update($error === null || $closedAnyway
                ? ['assistant_pushed_revision' => $revision, 'assistant_push_error' => null]
                : ['assistant_push_error' => $error]);
            if ($error !== null && ! $closedAnyway) {
                Log::warning('Site assistant push failed', ['site_id' => $site->id, 'site_slug' => $site->slug, 'enabled' => $enabled, 'reason' => $error]);
            }

            return $error === null || in_array($error, self::PERMANENT_ERRORS, true);
        } finally {
            $lock->release();
        }
    }

    /**
     * The regular health poll shows what the site really has: a difference (missed push, restored backup, CMS
     * updated or module switched on since) is sent again, a match closes a push that was left open, and requests that wait are noticed even when the
     * site's own signal got lost.
     */
    public function healFromHealth(Site $site): void
    {
        $assistant = $site->reportedSiteRequests()['assistant'] ?? null;
        if ($assistant === null) {
            return;
        }

        $allowed = self::allows($site);
        if ($assistant['enabled'] !== $allowed) {
            PushSiteAssistantJob::dispatch((string) $site->id);

            return;
        }
        // The site is as Plane wants it, whether or not the push that made it so was ever answered. Only when
        // nothing changed since the poll began: the answer may be older than the last click.
        $revision = (int) $site->assistant_revision;
        Site::query()->whereKey($site->id)->where('assistant_revision', $revision)
            ->where(static fn (Builder $query) => $query->whereNull('assistant_pushed_revision')->orWhere('assistant_pushed_revision', '<', $revision)->orWhereNotNull('assistant_push_error'))
            ->toBase()->update(['assistant_pushed_revision' => $revision, 'assistant_push_error' => null]);
        if ($allowed && $assistant['waiting'] > 0) {
            AssistantQueue::markWaiting($site);
        }
    }
}
