<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Jobs\FillThemeDataJob;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Agent\SiteAgentClient;
use App\Services\Agent\SiteHealthChecker;
use App\Services\Coolify\CoolifyApplicationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The persistent volume for storage/app/theme-data (the data packages of the installed
 * themes: sync.json, data/, content/). Without it every deploy dropped them.
 *
 * New sites get it at provision (`ops.deamon.docker_image.storages`). An existing Docker
 * Image site goes through three steps, none of which deploys anything:
 *
 *   attach  adds the volume to the Coolify app; the next deploy mounts it, empty
 *   deploy  whatever comes next (release, redeploy)
 *   fill    once, after that deploy: the CMS copies each theme's package from its own git
 *           clone (`themes/data-install`, only_if_missing). Files only: no theme file and
 *           no database row changes.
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

    /** Stays pending for the next deploy: the running container does not have the volume. */
    public const NOT_MOUNTED = 'not_mounted';

    /** Stays pending; the same call can work later. */
    public const FAILED = 'failed';

    /** Codes of data-install that no retry changes. */
    private const NO_SOURCE = 'data_package_missing';

    private const NOT_ON_SITE = 'theme_not_found';

    public function __construct(
        private readonly SiteAgentClient $agent,
        private readonly SiteHealthChecker $health,
    ) {}

    public static function mountPath(): string
    {
        return (string) config('ops.deamon.docker_image.storages.'.self::VOLUME);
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
     * @return array{state: string, changed: bool}
     */
    public function attach(Site $site): array
    {
        $state = $this->state($site);

        if ($state === self::ATTACHED) {
            // Added by hand, or a run that stopped between Coolify and this row.
            $unmarked = $site->theme_data_fill_pending_at === null && $site->theme_data_filled_at === null;
            if ($unmarked) {
                $this->mark($site, ['theme_data_fill_pending_at' => now()]);
            }

            return ['state' => $state, 'changed' => $unmarked];
        }

        if ($state !== self::MISSING) {
            return ['state' => $state, 'changed' => false];
        }

        CoolifyApplicationService::forSite($site)
            ->addPersistentStorage((string) $site->coolify_app_uuid, self::VOLUME, self::mountPath());

        $this->mark($site, [
            'theme_data_fill_pending_at' => now(),
            'theme_data_filled_at' => null,
            'theme_data_fill_error' => null,
        ]);
        $this->audit($site, 'site.theme_data_volume_added', ['volume' => self::VOLUME, 'mount_path' => self::mountPath()]);

        return ['state' => self::ATTACHED, 'changed' => true];
    }

    /**
     * After any finished deploy: fill the volume if the site still waits for it.
     */
    public static function dispatchAfterDeploy(Site $site): void
    {
        try {
            $pending = Site::query()->whereKey($site->getKey())->whereNotNull('theme_data_fill_pending_at')->exists();
            if ($pending) {
                $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));
                FillThemeDataJob::dispatch((string) $site->getKey())->delay($delay);
            }
        } catch (Throwable $exception) {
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
        $health = $this->health->check($site);
        if (! $health->ok) {
            return $this->notFilled($site, self::FAILED, 'CMS health: '.$health->safeMessage);
        }

        $themeData = $site->reportedThemeData();
        if ($themeData === null) {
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
        foreach ($this->themeIds($site) as $themeId) {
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

        $error = $noSource === [] ? null : 'No package on the site for: '.implode(', ', $noSource).'. Upload its data ZIP.';
        $this->mark($site, [
            'theme_data_fill_pending_at' => null,
            'theme_data_filled_at' => now(),
            'theme_data_fill_error' => $error,
        ]);
        $this->audit($site, 'site.theme_data_filled', ['themes' => $filled, 'no_source' => $noSource]);

        return ['result' => self::FILLED, 'filled' => $filled, 'no_source' => $noSource, 'error' => $error];
    }

    /**
     * Plane's installs plus the active theme the CMS reports (a theme uploaded in the
     * site's own admin has no Plane row). The system theme has no data package.
     *
     * @return list<string>
     */
    private function themeIds(Site $site): array
    {
        $ids = SiteThemeInstallation::query()
            ->with('theme')
            ->where('site_id', $site->id)
            ->get()
            ->toBase()
            ->map(static fn (SiteThemeInstallation $row): string => (string) $row->theme?->theme_id);

        $active = $site->last_health_payload['active_theme_id'] ?? null;
        if (is_string($active)) {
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
        $this->mark($site, ['theme_data_fill_error' => $error]);

        return ['result' => $result, 'filled' => $filled, 'no_source' => $noSource, 'error' => $error];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function mark(Site $site, array $values): void
    {
        if (isset($values['theme_data_fill_error'])) {
            $values['theme_data_fill_error'] = Str::limit((string) $values['theme_data_fill_error'], 250);
        }

        $site->forceFill($values)->save();
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(Site $site, string $action, array $after): void
    {
        $site->auditLogs()->create(['actor_user_id' => null, 'action' => $action, 'before' => null, 'after' => $after, 'ip' => null]);
    }
}
