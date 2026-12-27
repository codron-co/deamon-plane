<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Jobs\FillThemeDataJob;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Agent\SiteAgentClient;
use App\Services\Coolify\CoolifyAppGuard;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Coolify\Dto\CoolifyStorages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The persistent volume for storage/app/theme-data (the data packages of the installed
 * themes: sync.json, data/, content/). Without it every deploy dropped them.
 *
 * A new site gets it at provision once `ops.deamon.docker_image.theme_data_volume.provision`
 * is on. An existing site goes through three steps, none of which deploys anything:
 *
 *   attach  adds the volume to the Coolify app and marks the site pending; the next deploy
 *           mounts it, empty
 *   deploy  whatever comes next, through Plane or not (release.sh, Coolify)
 *   fill    once: the first health poll that reports the volume mounted queues it. The CMS
 *           copies each theme's package from its own git clone (`themes/data-install`,
 *           only_if_missing). Files only: no theme file and no database row changes.
 *
 * A theme without a clone on the site (uploaded as a ZIP) cannot be filled; it is kept in
 * `theme_data_fill_error` and listed by `ops:theme-data-volume status`.
 * Runbook: docs/runbooks/theme-data-volume.md.
 */
class ThemeDataVolume
{
    public const VOLUME = 'deamon-theme-data';

    public const ATTACHED = 'attached';

    public const MISSING = 'missing';

    public const COMPOSE = 'compose';

    public const CMS_TOO_OLD = 'cms_too_old';

    /** The fill is done; `theme_data_fill_error` may still name themes without a source. */
    public const FILLED = 'filled';

    /** Stays pending: the running container does not have the volume yet. */
    public const NOT_MOUNTED = 'not_mounted';

    /** Stays pending; the same call can work later. */
    public const FAILED = 'failed';

    /** Health polls (every 5-15 min) retry a pending site at most this often. */
    public const RETRY_MINUTES = 30;

    /** Codes of data-install that no retry changes. */
    private const NO_SOURCE = 'data_package_missing';

    private const NOT_ON_SITE = 'theme_not_found';

    public function __construct(
        private readonly SiteAgentClient $agent,
    ) {}

    public static function mountPath(): string
    {
        return (string) config('ops.deamon.docker_image.theme_data_volume.mount_path');
    }

    /**
     * @return Builder<Site>
     */
    public static function sites(): Builder
    {
        return Site::query()
            ->whereNotNull('coolify_app_uuid')
            ->where('coolify_app_uuid', '!=', '')
            ->whereNotIn('status', [SiteStatus::Draft->value, SiteStatus::Archived->value])
            ->orderBy('slug');
    }

    /**
     * Reads Coolify only.
     *
     * @return self::ATTACHED|self::MISSING|self::COMPOSE|self::CMS_TOO_OLD
     */
    public function state(Site $site): string
    {
        app(CoolifyAppGuard::class)->assertSite($site);

        $coolify = CoolifyApplicationService::forSite($site);
        $uuid = (string) $site->coolify_app_uuid;

        if ($coolify->listStorages($uuid)->hasMountPath(self::mountPath())) {
            return self::ATTACHED;
        }

        // Compose apps get the volume from the CMS repo's docker-compose.coolify.yml.
        if (! $coolify->getApp($uuid)->isDockerImagePack()) {
            return self::COMPOSE;
        }

        // An image without the entrypoint's chown leaves the new volume root-owned and
        // theme installs and data uploads fail. `theme_data` in health marks the new image.
        return $site->reportedThemeData() === null ? self::CMS_TOO_OLD : self::MISSING;
    }

    /**
     * Adds the volume when it is missing and marks the site for the one-time fill.
     * Running it again changes nothing. Never deploys.
     *
     * A volume that is already there without a mark (added by hand, a run that stopped
     * between Coolify and this row) only gets the mark. So does a compose app: its volume
     * comes with the CMS repo's compose file on a later deploy.
     *
     * @param  bool  $apply  false: only answer what would happen
     * @return array{state: string, add: bool, mark: bool}
     */
    public function attach(Site $site, bool $apply): array
    {
        $state = $this->state($site);
        $add = $state === self::MISSING;
        $mark = $add || (in_array($state, [self::ATTACHED, self::COMPOSE], true)
            && $site->theme_data_fill_pending_at === null
            && $site->theme_data_filled_at === null);

        if ($apply && $add) {
            self::add($site, CoolifyApplicationService::forSite($site));
        } elseif ($apply && $mark) {
            self::markPending($site);
        }

        return ['state' => $state, 'add' => $add, 'mark' => $mark];
    }

    /**
     * SiteProvisioner, for a new app and for a re-provision of an existing one.
     */
    public static function addOnProvision(Site $site, CoolifyApplicationService $coolify, CoolifyStorages $mounted): void
    {
        if (config('ops.deamon.docker_image.theme_data_volume.provision') === true && ! $mounted->hasMountPath(self::mountPath())) {
            self::add($site, $coolify);
        }
    }

    private static function add(Site $site, CoolifyApplicationService $coolify): void
    {
        $coolify->addPersistentStorage((string) $site->coolify_app_uuid, self::VOLUME, self::mountPath());
        self::markPending($site);
        self::audit($site, 'site.theme_data_volume_added', ['volume' => self::VOLUME, 'mount_path' => self::mountPath()]);
    }

    private static function markPending(Site $site): void
    {
        self::mark($site, [
            'theme_data_fill_pending_at' => now(),
            'theme_data_filled_at' => null,
            'theme_data_fill_error' => null,
        ]);
    }

    /**
     * Every successful health poll: a pending site whose container now has the volume is
     * filled. Tied to what the site reports, not to a deploy event: channel switches, first
     * deploys and releases outside Plane all end here. One try per RETRY_MINUTES.
     */
    public static function fillFromHealth(Site $site): void
    {
        if ($site->theme_data_fill_pending_at === null || ($site->reportedThemeData()['mounted'] ?? false) !== true) {
            return;
        }

        if (! Cache::add('theme-data-fill:'.$site->id, true, now()->addMinutes(self::RETRY_MINUTES))) {
            return;
        }

        try {
            // The old container of a rolling update may still answer for a moment.
            FillThemeDataJob::dispatch((string) $site->id)->delay(now()->addMinute());
        } catch (Throwable $exception) {
            // A queue that is down must not fail the health poll.
            Log::warning('site.theme_data_fill_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Asks the CMS to put each installed theme's package back. Packages that are
     * already there are kept, so a second run is harmless.
     *
     * @return array{result: string, filled: list<string>, no_source: list<string>, error: string|null}
     */
    public function fill(Site $site): array
    {
        // The agent directly, not SiteHealthChecker: its poll is what queues this fill.
        $health = $this->agent->health($site);
        if (! $health->ok) {
            return $this->notFilled($site, self::FAILED, 'CMS health: '.$health->safeMessage);
        }

        $themeData = $health->summary['theme_data'] ?? null;
        if (! is_array($themeData)) {
            return $this->notFilled($site, self::CMS_TOO_OLD, 'CMS does not report theme_data; deploy a newer image first.');
        }
        if (! $themeData['mounted']) {
            return $this->notFilled($site, self::NOT_MOUNTED, 'Volume not mounted yet; it comes with the next deploy.');
        }
        if (! $themeData['writable']) {
            return $this->notFilled($site, self::FAILED, 'Volume is not writable for www-data.');
        }

        $filled = [];
        $noSource = [];
        $failed = [];
        foreach ($this->themeIds($site, $health->activeThemeId) as $themeId) {
            $result = $this->agent->installThemeData($site, ['theme_id' => $themeId, 'only_if_missing' => true]);

            if ($result->ok) {
                $filled[] = $themeId;
            } elseif ($result->errorCode === self::NO_SOURCE) {
                $noSource[] = $themeId;
            } elseif ($result->errorCode !== self::NOT_ON_SITE) {
                $failed[] = $themeId.' ('.$result->safeMessage.')';
            }
        }

        if ($failed !== []) {
            return $this->notFilled($site, self::FAILED, implode(', ', $failed), $filled, $noSource);
        }

        $unconfirmed = $this->unconfirmed($site, $noSource);
        if ($unconfirmed !== null) {
            return $this->notFilled($site, self::FAILED, $unconfirmed, $filled, $noSource);
        }

        $error = $noSource === [] ? null : 'No package on the site for: '.implode(', ', $noSource).'. Upload its data ZIP.';
        self::mark($site, [
            'theme_data_fill_pending_at' => null,
            'theme_data_filled_at' => now(),
            'theme_data_fill_error' => $error,
        ]);
        self::audit($site, 'site.theme_data_filled', ['themes' => $filled, 'no_source' => $noSource]);

        return ['result' => self::FILLED, 'filled' => $filled, 'no_source' => $noSource, 'error' => $error];
    }

    /**
     * During a rolling update the old container may have answered the requests: it has no
     * volume, so the packages went nowhere. The site is filled only when health, read again
     * afterwards, reports the volume and the active theme's package on it.
     *
     * @param  list<string>  $noSource
     */
    private function unconfirmed(Site $site, array $noSource): ?string
    {
        $health = $this->agent->health($site);
        $themeData = $health->summary['theme_data'] ?? null;

        if (! $health->ok || ! is_array($themeData) || ! $themeData['mounted']) {
            return 'Not confirmed: health after the fill does not report the mounted volume.';
        }

        $active = $health->activeThemeId;
        $confirmed = match (true) {
            $active === null, $active === ControlPlaneAgentContract::SYSTEM_THEME_ID => true, // no package
            in_array($active, $noSource, true) => true, // reported as without a source
            // `theme`: legacy combined layout, read from the themes volume.
            default => in_array($themeData['package'], ['installed', 'theme'], true),
        };

        return $confirmed ? null : 'Not confirmed: health after the fill reports package='.($themeData['package'] ?? '-').' for '.$active.'.';
    }

    /**
     * Plane's installs plus the active theme the CMS reports (a theme uploaded in the
     * site's own admin has no Plane row). The system theme has no data package.
     *
     * @return list<string>
     */
    private function themeIds(Site $site, ?string $active): array
    {
        $ids = SiteThemeInstallation::query()
            ->with('theme')
            ->where('site_id', $site->id)
            ->get()
            ->toBase()
            ->map(static fn (SiteThemeInstallation $row): string => (string) $row->theme?->theme_id);

        if ($active !== null) {
            $ids->prepend($active);
        }

        return $ids
            ->reject(static fn (string $id): bool => $id === '' || $id === ControlPlaneAgentContract::SYSTEM_THEME_ID)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $filled
     * @param  list<string>  $noSource
     * @return array{result: string, filled: list<string>, no_source: list<string>, error: string}
     */
    private function notFilled(Site $site, string $result, string $error, array $filled = [], array $noSource = []): array
    {
        self::mark($site, ['theme_data_fill_error' => $error]);

        return ['result' => $result, 'filled' => $filled, 'no_source' => $noSource, 'error' => $error];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function mark(Site $site, array $values): void
    {
        if (isset($values['theme_data_fill_error'])) {
            $values['theme_data_fill_error'] = Str::limit((string) $values['theme_data_fill_error'], 250);
        }

        $site->forceFill($values)->save();
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private static function audit(Site $site, string $action, array $after): void
    {
        $site->auditLogs()->create(['actor_user_id' => null, 'action' => $action, 'before' => null, 'after' => $after, 'ip' => null]);
    }
}
