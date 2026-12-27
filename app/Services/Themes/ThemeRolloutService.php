<?php

namespace App\Services\Themes;

use App\Enums\ThemeInstallationStatus;
use App\Jobs\ThemeInstallJob;
use App\Jobs\ThemeRollbackJob;
use App\Jobs\ThemeUpdateJob;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Agent\SiteAgentClient;
use App\Services\Agent\SiteHealthChecker;
use App\Services\Agent\ThemeAgentResult;
use App\Services\GitHub\GitHubApiException;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\GitHubCredentialsException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ThemeRolloutService
{
    private const INSTALL_PROGRESS_KEY = 'theme-install-progress:';

    /** As long as the install job's unique lock. */
    private const INSTALL_PROGRESS_TTL = 2400;

    /** Audit action of an operation that gave up on a locked site. */
    private const SYNC_LOCK_FAILED_ACTIONS = [
        'install' => 'theme.install_failed',
        'update' => 'theme.update_failed',
        'activate' => 'theme.activate_failed',
        'sync' => 'theme.sync_failed',
        'rollback_files' => 'theme.files_rollback_failed',
        'rollback_sync' => 'theme.sync_rollback_failed',
    ];

    public function __construct(
        private readonly ThemeVisibilityGate $visibility = new ThemeVisibilityGate,
        private readonly ThemeVersionGate $versions = new ThemeVersionGate,
        private readonly SiteAgentClient $agent = new SiteAgentClient,
        private readonly GitHubAppClient $github = new GitHubAppClient,
        private readonly ThemeSmokeCheck $smoke = new ThemeSmokeCheck,
    ) {}

    /**
     * @param  array{ref?: string, activate?: bool, sync?: bool, confirmed?: bool}  $options
     */
    public function assign(Site $site, Theme $theme, ?User $actor, ?string $ip, array $options = []): SiteThemeInstallation
    {
        $this->visibility->assertAssignable($theme, $site);
        $this->assertMutableTheme($theme);

        // theme.json minimum_deamon_version: a theme built for a newer CMS calls core
        // views and routes this site does not have yet. Refuse before anything moves.
        if ($this->versions->shouldSkip($site, $theme)) {
            throw new ThemeRolloutException(__('sites.theme_flash.cms_too_old', [
                'minimum' => (string) $theme->minimum_deamon_version,
                'reported' => (string) $site->reportedDeamonVersion(),
            ]));
        }

        $activate = (bool) ($options['activate'] ?? false);
        if ($activate && ! ($options['confirmed'] ?? false)) {
            throw new ThemeRolloutException(
                'Activating a theme on a live site requires confirmation. This replaces the CMS active theme.',
            );
        }

        if (! $site->hasAgentSecret()) {
            throw new ThemeRolloutException(
                'Site has no agent secret. Inject CONTROL_PLANE_AGENT_SECRET before assigning a theme.',
            );
        }

        $ref = trim((string) ($options['ref'] ?? ''));
        if ($ref === '') {
            $ref = ThemeRef::defaultRef($theme);
        }

        // The CMS fetches a commit by its full SHA only.
        if (ThemeRef::isShortCommit($ref)) {
            $full = $this->refHead($theme, $ref);
            if ($full === null || ! ThemeRef::isCommit($full) || ! str_starts_with(strtolower($full), strtolower($ref))) {
                throw new ThemeRolloutException(__('sites.theme_flash.short_sha_unresolved', ['ref' => $ref]));
            }
            $ref = $full;
        }
        if (ThemeRef::isCommit($ref)) {
            $ref = strtolower($ref);
        }

        $sync = (bool) ($options['sync'] ?? $activate);
        if ($sync) {
            $this->assertContentSyncAllowed($site, $theme);
        }

        $existing = SiteThemeInstallation::query()
            ->where('site_id', $site->id)
            ->where('theme_id', $theme->id)
            ->first();
        if ($existing instanceof SiteThemeInstallation) {
            $this->assertNoThemeJobRunning($existing);
        }

        $installation = DB::transaction(function () use ($site, $theme, $ref, $actor, $ip): SiteThemeInstallation {
            $installation = SiteThemeInstallation::query()->firstOrNew([
                'site_id' => $site->id,
                'theme_id' => $theme->id,
            ]);

            // A new ref is a new source: the old pin belongs to the previous ref and
            // would otherwise be installed again (the pin wins in themePayload).
            if ($installation->exists && (string) $installation->ref !== $ref && $installation->pinned_sha !== null) {
                $installation->previous_pinned_sha = $installation->pinned_sha;
                $installation->pinned_sha = null;
            }

            $installation->ref = $ref;
            $installation->status = ThemeInstallationStatus::Pending;
            $installation->last_error = null;
            $installation->auto_update = $installation->exists
                ? (bool) $installation->auto_update
                : (bool) config('ops.themes.auto_update_default', false);
            $installation->save();

            $site->auditLogs()->create([
                'actor_user_id' => $actor?->id,
                'action' => 'theme.assign_started',
                'after' => $this->auditSnapshot($installation->fresh() ?? $installation, $theme),
                'ip' => $ip,
            ]);

            return $installation->fresh() ?? $installation;
        });

        self::forgetInstallProgress($installation);

        ThemeInstallJob::dispatch(
            $installation->id,
            $activate,
            $sync,
            $actor?->id,
            $ip,
        );

        return $installation->fresh() ?? $installation;
    }

    public function updateToLatest(
        SiteThemeInstallation $installation,
        ?User $actor,
        ?string $ip,
        bool $fromWebhook = false,
        int $delaySeconds = 0,
    ): void {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            return;
        }

        $this->assertNoRollbackPending($installation);

        if ($this->versions->shouldSkip($site, $theme)) {
            $site->auditLogs()->create([
                'actor_user_id' => $actor?->id,
                'action' => 'theme.update_skipped_version',
                'after' => [
                    'theme_id' => $theme->theme_id,
                    'minimum_deamon_version' => $theme->minimum_deamon_version,
                    'reported_deamon_version' => $site->reportedDeamonVersion(),
                    'from_webhook' => $fromWebhook,
                ],
                'ip' => $ip,
            ]);

            return;
        }

        // An unattended update on a CMS that cannot keep site-edited theme files
        // (before 1.2.32, or version unknown) would silently overwrite them. The
        // operator can still update by hand after reading the warning on the site.
        if ($fromWebhook && ! $site->keepsThemeFileCustomizationsOnUpdate()) {
            $site->auditLogs()->create([
                'actor_user_id' => null,
                'action' => 'theme.update_skipped_customizations',
                'after' => [
                    'theme_id' => $theme->theme_id,
                    'reported_deamon_version' => $site->reportedDeamonVersion(),
                    'from_webhook' => true,
                ],
                'ip' => $ip,
            ]);

            return;
        }

        $pending = ThemeUpdateJob::dispatch($installation->id, $actor?->id, $ip, $fromWebhook);
        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }
    }

    /**
     * Merge (default) adds what the package has and keeps rows the site owner
     * edited. Overwrite also replaces those edits and is never deferred, so the
     * operator sees it run against the state they confirmed.
     *
     * @return 'ran'|'deferred'
     */
    public function syncNow(
        SiteThemeInstallation $installation,
        ?User $actor,
        ?string $ip,
        string $mode = ControlPlaneAgentContract::SYNC_MODE_MERGE,
    ): string {
        if (! in_array($mode, [ControlPlaneAgentContract::SYNC_MODE_MERGE, ControlPlaneAgentContract::SYNC_MODE_OVERWRITE], true)) {
            throw new ThemeRolloutException('Theme sync mode must be merge or overwrite.');
        }

        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            throw new ThemeRolloutException('Installation is missing site or theme.');
        }

        if (! $site->hasAgentSecret()) {
            throw new ThemeRolloutException('Site has no agent secret.');
        }

        $this->assertNoRollbackPending($installation);

        try {
            $this->assertContentSyncAllowed($site, $theme);
        } catch (ThemeRolloutException $exception) {
            // A deferred sync refused here must not fire on a later deploy once the hold lifts.
            if ($installation->pending_sync_after_deploy) {
                $installation->pending_sync_after_deploy = false;
                $installation->save();
            }

            throw $exception;
        }

        if ($mode === ControlPlaneAgentContract::SYNC_MODE_MERGE && $this->deferSyncIfDeployOpen($installation, $site)) {
            return 'deferred';
        }

        $result = $this->syncWithDataRepair($site, $theme, $actor, $ip, $mode);

        // Locked: nothing ran on the site. Keep the row (and a deferred sync's flag)
        // as it was; the caller retries (ThemeSyncAfterDeployJob) or the operator does.
        if ($result->isSyncLocked()) {
            $this->syncLocked($site, $theme, $actor, $ip, 'sync', $result);
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $result->ok ? 'theme.sync_succeeded' : 'theme.sync_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'mode' => $mode,
                'ok' => $result->ok,
            ],
            'ip' => $ip,
        ]);

        if (! $result->ok) {
            $installation->status = ThemeInstallationStatus::Error;
            $installation->last_error = $result->safeMessage;
            $installation->save();

            throw new ThemeRolloutException($result->safeMessage);
        }

        // A sync that succeeded — including one that only succeeded after the
        // data-package repair below — must clear the error a previous attempt
        // parked on the row, or the panel keeps showing a fixed failure.
        if ($installation->status === ThemeInstallationStatus::Error) {
            $installation->status = ThemeInstallationStatus::Active;
        }

        $installation->pending_sync_after_deploy = false;
        $installation->last_error = null;
        if ($result->taskId !== null) {
            $installation->last_sync_task_id = $result->taskId;
        }
        $installation->save();

        if (! $this->guardStorefront($installation, $site, $theme, 'sync', $actor, $ip)) {
            throw new ThemeRolloutException((string) $installation->last_error);
        }

        return 'ran';
    }

    /**
     * Asks the CMS to restore the rows the last theme sync task changed.
     */
    public function rollbackLastSync(SiteThemeInstallation $installation, ?User $actor, ?string $ip): void
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;
        $taskId = (string) $installation->last_sync_task_id;

        if ($site === null || $theme === null) {
            throw new ThemeRolloutException('Installation is missing site or theme.');
        }

        if ($taskId === '') {
            throw new ThemeRolloutException(__('sites.theme_flash.sync_rollback_unavailable'));
        }

        $result = $this->agent->rollbackThemeSync($site, ['task_id' => $taskId]);

        if ($result->isSyncLocked()) {
            $this->syncLocked($site, $theme, $actor, $ip, 'rollback_sync', $result);
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $result->ok ? 'theme.sync_rollback_succeeded' : 'theme.sync_rollback_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'task_id' => $taskId,
                'ok' => $result->ok,
                'error' => $result->ok ? null : $result->safeMessage,
            ],
            'ip' => $ip,
        ]);

        if (! $result->ok) {
            throw new ThemeRolloutException($result->safeMessage);
        }

        $installation->last_sync_task_id = null;
        $installation->save();
    }

    /**
     * Puts the theme files back on the commit that ran before the last update.
     * The two SHAs swap, so the operator can move forward again the same way.
     */
    public function rollbackThemeFiles(SiteThemeInstallation $installation, ?User $actor, ?string $ip): void
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;
        $previousSha = (string) $installation->previous_pinned_sha;

        if ($site === null || $theme === null) {
            throw new ThemeRolloutException('Installation is missing site or theme.');
        }

        if ($previousSha === '') {
            throw new ThemeRolloutException(__('sites.theme_flash.files_rollback_unavailable'));
        }

        $this->assertMutableTheme($theme);

        $result = $this->healMissing($site, $theme, $actor, $ip, fn (): ThemeAgentResult => $this->agent->updateTheme($site, $this->themePayload($theme, $installation, sha: $previousSha)));

        if ($result->isSyncLocked()) {
            $this->syncLocked($site, $theme, $actor, $ip, 'rollback_files', $result);
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $result->ok ? 'theme.files_rollback_succeeded' : 'theme.files_rollback_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'from_sha' => $installation->pinned_sha,
                'to_sha' => $previousSha,
                'ok' => $result->ok,
                'error' => $result->ok ? null : $result->safeMessage,
            ],
            'ip' => $ip,
        ]);

        if (! $result->ok) {
            throw new ThemeRolloutException($result->safeMessage);
        }

        $installation->previous_pinned_sha = $installation->pinned_sha;
        $installation->pinned_sha = $result->sha ?? $previousSha;
        $installation->status = ThemeInstallationStatus::Active;
        $installation->last_error = null;
        $installation->save();
    }

    public function activate(SiteThemeInstallation $installation, ?User $actor, ?string $ip, bool $confirmed): void
    {
        if (! $confirmed) {
            throw new ThemeRolloutException(
                'Activating a theme on a live site requires confirmation. This replaces the CMS active theme.',
            );
        }

        $this->runActivate($installation, $actor, $ip);
    }

    public function setAutoUpdate(SiteThemeInstallation $installation, bool $enabled, ?User $actor, ?string $ip): void
    {
        $before = (bool) $installation->auto_update;
        $installation->auto_update = $enabled;
        $installation->save();

        $installation->site?->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.auto_update_changed',
            'before' => ['auto_update' => $before],
            'after' => [
                'auto_update' => $enabled,
                'theme_id' => $installation->theme?->theme_id,
            ],
            'ip' => $ip,
        ]);
    }

    public function performInstall(SiteThemeInstallation $installation, bool $activate, bool $sync, ?User $actor, ?string $ip): void
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            return;
        }

        if ($theme->theme_id === ControlPlaneAgentContract::SYSTEM_THEME_ID) {
            $this->markError(
                $installation,
                $site,
                $theme,
                $actor,
                $ip,
                'theme.install_failed',
                (string) __('agent.theme.system_theme_agent'),
            );

            return;
        }

        $installation->status = ThemeInstallationStatus::Installing;
        $installation->last_error = null;
        $installation->save();
        // Every attempt (also a sync-lock retry) marks the row alive for releaseStaleJobLocks.
        $installation->touch();

        // A sync-lock retry resumes after the steps an earlier attempt finished:
        // the files stay at the SHA that attempt installed and activation is not
        // sent (and audited) twice.
        $progress = self::installProgress($installation);

        if (! in_array('install', $progress, true)) {
            try {
                $payload = $this->themePayload($theme, $installation);
            } catch (ThemeRolloutException $exception) {
                $this->markError($installation, $site, $theme, $actor, $ip, 'theme.install_failed', $exception->getMessage());

                return;
            }
            $result = $this->agent->installTheme($site, $payload);

            if ($result->isSyncLocked()) {
                $this->syncLocked($site, $theme, $actor, $ip, 'install', $result);
            }

            if (! $result->ok) {
                self::forgetInstallProgress($installation);
                $this->markError($installation, $site, $theme, $actor, $ip, 'theme.install_failed', $result->safeMessage);

                return;
            }

            $installedSha = $result->sha ?? (is_string($payload['sha'] ?? null) ? $payload['sha'] : null);
            if ($installedSha !== null) {
                $installation->pinned_sha = $installedSha;
                $installation->save();
            }

            $progress = self::rememberInstallStep($installation, $progress, 'install');
        }

        if ($activate && ! in_array('activate', $progress, true)) {
            try {
                $this->runActivate($installation, $actor, $ip);
            } catch (ThemeSyncLockedException $locked) {
                throw $locked;
            } catch (ThemeRolloutException) {
                // runActivate parked the row in error with theme.activate_failed.
                self::forgetInstallProgress($installation);

                return;
            }

            $progress = self::rememberInstallStep($installation, $progress, 'activate');
        }

        if ($sync) {
            if (! $this->deferSyncIfDeployOpen($installation, $site)) {
                $syncResult = $this->syncWithDataRepair($site, $theme, $actor, $ip);
                if ($syncResult->isSyncLocked()) {
                    $this->syncLocked($site, $theme, $actor, $ip, 'sync', $syncResult);
                }
                if (! $syncResult->ok) {
                    self::forgetInstallProgress($installation);
                    $this->markError($installation, $site, $theme, $actor, $ip, 'theme.sync_failed', $syncResult->safeMessage);

                    return;
                }

                $installation->pending_sync_after_deploy = false;
                $installation->save();
            }
        }

        // Not activated in this run (no activate, or a retry that resumed after it).
        if ($installation->status === ThemeInstallationStatus::Installing) {
            $installation->status = ThemeInstallationStatus::Active;
            $installation->last_error = null;
            $installation->save();
        }

        self::forgetInstallProgress($installation);

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.install_succeeded',
            'after' => $this->auditSnapshot($installation->fresh() ?? $installation, $theme),
            'ip' => $ip,
        ]);

        $this->guardStorefront($installation, $site, $theme, 'install', $actor, $ip);
    }

    public function performUpdate(SiteThemeInstallation $installation, ?User $actor, ?string $ip, bool $fromWebhook = false): void
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            return;
        }

        if ($theme->theme_id === ControlPlaneAgentContract::SYSTEM_THEME_ID) {
            $this->markError(
                $installation,
                $site,
                $theme,
                $actor,
                $ip,
                'theme.update_failed',
                (string) __('agent.theme.system_theme_agent'),
            );

            return;
        }

        $installation->status = ThemeInstallationStatus::Updating;
        $installation->last_error = null;
        $installation->save();
        $installation->touch();

        try {
            $payload = $this->themePayload($theme, $installation, preferLatest: true);
        } catch (ThemeRolloutException $exception) {
            $this->markError($installation, $site, $theme, $actor, $ip, 'theme.update_failed', $exception->getMessage());

            return;
        }
        $result = $this->healMissing($site, $theme, $actor, $ip, fn (): ThemeAgentResult => $this->agent->updateTheme($site, $payload));

        if ($result->isSyncLocked()) {
            $this->syncLocked($site, $theme, $actor, $ip, 'update', $result);
        }

        if (! $result->ok) {
            $this->markError($installation, $site, $theme, $actor, $ip, 'theme.update_failed', $result->safeMessage);

            return;
        }

        $installedSha = $result->sha ?? (is_string($payload['sha'] ?? null) ? $payload['sha'] : null);

        if ($installedSha !== null && $installedSha !== $installation->pinned_sha) {
            $installation->previous_pinned_sha = $installation->pinned_sha;
            $installation->pinned_sha = $installedSha;
        }

        if ($fromWebhook) {
            $installation->updated_from_webhook_at = now();
        }

        // CMS 1.2.31+ keeps theme files the site edited and lists them; older CMS
        // omits the key, so keep whatever an earlier update reported.
        if ($result->customizations !== null) {
            $installation->customized_files = $result->customizations;
        }

        $installation->status = ThemeInstallationStatus::Active;
        $installation->last_error = null;
        $installation->save();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $fromWebhook ? 'theme.webhook_updated' : 'theme.update_succeeded',
            'after' => [
                ...$this->auditSnapshot($installation->fresh() ?? $installation, $theme),
                'customizations' => $result->customizations,
            ],
            'ip' => $ip,
        ]);

        $this->guardStorefront($installation, $site, $theme, 'update', $actor, $ip);
    }

    /**
     * The agent reporting success does not mean the storefront renders: moonagro's
     * new theme installed cleanly and /timeline 500'd on a core partial the CMS
     * volume lacked. GET the pages; on a 5xx decide whose fault it is.
     *
     * - The CMS reports its core theme stale → not this theme. The health poll
     *   restarts the app (CoreThemeHealer); the theme change stays.
     * - Otherwise undo what just ran: an update goes back to the previous commit,
     *   a sync restores the rows it changed. A first install has nothing to go back
     *   to, so it only turns red with the failing pages.
     *
     * Only the active theme renders the storefront, so an inactive install is not checked.
     *
     * @param  'install'|'update'|'sync'  $change
     */
    private function guardStorefront(
        SiteThemeInstallation $installation,
        Site $site,
        Theme $theme,
        string $change,
        ?User $actor,
        ?string $ip,
    ): bool {
        $installation->refresh();
        if (! $installation->is_active || $installation->status === ThemeInstallationStatus::Error) {
            return true;
        }

        $smoke = $this->smoke->run($site, $theme);
        if (! $smoke->failed()) {
            return true;
        }

        $health = app(SiteHealthChecker::class)->check($site);
        $coreStale = ($health->summary['core_theme_in_sync'] ?? null) === false;
        $rolledBack = $coreStale ? null : $this->rollbackAfterSmoke($installation, $change, $smoke->summary(), $actor, $ip);

        $message = match (true) {
            $coreStale => __('sites.theme_flash.smoke_core_stale', ['pages' => $smoke->summary()]),
            $rolledBack !== null => __('sites.theme_flash.smoke_rolled_back_'.$rolledBack, ['pages' => $smoke->summary()]),
            default => __('sites.theme_flash.smoke_failed', ['pages' => $smoke->summary()]),
        };

        $installation->refresh();
        $installation->status = ThemeInstallationStatus::Error;
        $installation->last_error = $message;
        $installation->save();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.smoke_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'change' => $change,
                'failures' => $smoke->failures,
                'core_theme_stale' => $coreStale,
                'rolled_back' => $rolledBack,
            ],
            'ip' => $ip,
        ]);

        return false;
    }

    /**
     * A locked site cannot be rolled back now; ThemeRollbackJob asks again with the
     * same limit as the other theme jobs so a broken storefront is not left as is.
     *
     * @return 'files'|'sync'|'queued'|null what was undone
     */
    private function rollbackAfterSmoke(SiteThemeInstallation $installation, string $change, string $pages, ?User $actor, ?string $ip): ?string
    {
        try {
            if ($change === 'update' && filled($installation->previous_pinned_sha)) {
                $this->rollbackThemeFiles($installation, $actor, $ip);

                return 'files';
            }

            if ($change === 'sync' && filled($installation->last_sync_task_id)) {
                $this->rollbackLastSync($installation, $actor, $ip);

                return 'sync';
            }
        } catch (ThemeSyncLockedException) {
            $installation->refresh();
            ThemeRollbackJob::dispatch(
                $installation->id,
                $change === 'update' ? 'files' : 'sync',
                $pages,
                expectedSha: $installation->pinned_sha,
                targetSha: $installation->previous_pinned_sha,
                taskId: $installation->last_sync_task_id !== null ? (string) $installation->last_sync_task_id : null,
            )->delay(now()->addSeconds(ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS));

            return 'queued';
        } catch (ThemeRolloutException) {
            // The rollback's own audit row names why; the smoke failure still stands.
        }

        return null;
    }

    /**
     * While a Coolify deploy is still open, theme sync must not hit the site agent.
     * Mark the installation so ThemeSyncAfterDeployJob can fire sync after finish.
     */
    private function deferSyncIfDeployOpen(SiteThemeInstallation $installation, Site $site): bool
    {
        $open = Deployment::query()
            ->where('site_id', $site->id)
            ->whereNull('finished_at')
            ->exists();

        if (! $open) {
            return false;
        }

        $installation->pending_sync_after_deploy = true;
        $installation->save();

        return true;
    }

    /**
     * The CMS reports `data_package_missing` when the site has no theme-data root —
     * typically a theme installed by an agent older than CMS 1.2.14, which published
     * only the `theme/` subtree. Install the data package from the clone once, then
     * retry the sync so the operator does not need SSH.
     */
    private function syncWithDataRepair(
        Site $site,
        Theme $theme,
        ?User $actor,
        ?string $ip,
        string $mode = ControlPlaneAgentContract::SYNC_MODE_MERGE,
    ): ThemeAgentResult {
        $body = ControlPlaneAgentContract::syncBody($theme->theme_id, ControlPlaneAgentContract::SYNC_ACTION_ALL, $mode);
        $result = $this->healMissing($site, $theme, $actor, $ip, fn (): ThemeAgentResult => $this->agent->syncTheme($site, $body));

        if ($result->ok || $result->errorCode !== 'data_package_missing') {
            return $result;
        }

        $repair = $this->agent->installThemeData($site, ['theme_id' => $theme->theme_id]);

        // Locked: the caller audits theme.sync_locked; a data_install_failed row
        // would report a failure that did not happen.
        if ($repair->isSyncLocked()) {
            return $repair;
        }

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $repair->ok ? 'theme.data_installed' : 'theme.data_install_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'ok' => $repair->ok,
                'error' => $repair->ok ? null : $repair->safeMessage,
            ],
            'ip' => $ip,
        ]);

        // The repair is a best-effort side quest, so its own failure mode (a 404 on
        // a CMS older than 1.2.14, a pruned clone) is only audit detail. Surface the
        // original sync error, which names the missing data package for the operator.
        if (! $repair->ok) {
            return $result;
        }

        return $this->agent->syncTheme($site, $body);
    }

    /**
     * Install (re)publishes what the site already runs, so the pinned SHA wins.
     * Update moves the site forward, so the catalog's latest SHA wins; the pin
     * is only a fallback while the catalog has not seen a push yet.
     *
     * `latest_sha` is the head of the catalog's default branch only: an install on
     * another branch or tag follows that ref's own head, and a commit ref is fixed
     * (cloned from the default branch, then checked out).
     *
     * @return array<string, mixed>
     *
     * @throws ThemeRolloutException when GitHub gives no token for the theme's repo
     */
    private function themePayload(
        Theme $theme,
        SiteThemeInstallation $installation,
        bool $preferLatest = false,
        ?string $sha = null,
    ): array {
        $ref = trim((string) $installation->ref) ?: ThemeRef::defaultRef($theme);

        if (ThemeRef::isCommit($ref)) {
            $sha ??= $ref;
        } elseif (ThemeRef::tracksDefault($theme, $ref)) {
            $sha ??= $preferLatest
                ? ($theme->latest_sha ?: $installation->pinned_sha)
                : ($installation->pinned_sha ?: $theme->latest_sha);
        } else {
            $sha ??= $preferLatest
                ? ($this->refHead($theme, $ref) ?? $installation->pinned_sha)
                : ($installation->pinned_sha ?: $this->refHead($theme, $ref));
        }

        $cloneToken = null;

        try {
            $theme->loadMissing('gitConnection');
            $cloneToken = $this->github->mintCloneToken((string) $theme->repo_full_name, $theme->gitConnection);
        } catch (GitHubCredentialsException) {
            $cloneToken = null;
        } catch (GitHubApiException $exception) {
            throw new ThemeRolloutException(__('sites.theme_flash.clone_token_refused', [
                'repo' => $theme->repo_full_name ?: '-',
                'status' => $exception->status ?: '-',
            ]), 0, $exception);
        }

        return ControlPlaneAgentContract::installBody(
            $theme->theme_id,
            $theme->repo_full_name,
            ThemeRef::cloneRef($theme, $ref),
            is_string($sha) && $sha !== '' ? $sha : null,
            is_string($cloneToken) && $cloneToken !== '' ? $cloneToken : null,
        );
    }

    /**
     * Head commit of a branch or tag (or the full SHA of an abbreviated commit),
     * read with the theme's own Git connection. Null when GitHub cannot be asked:
     * the CMS then installs the ref's head as cloned.
     */
    private function refHead(Theme $theme, string $ref): ?string
    {
        if ((string) $theme->repo_full_name === '') {
            return null;
        }

        try {
            $theme->loadMissing('gitConnection');
            $client = $theme->gitConnection !== null
                ? GitHubAppClient::fromConnection($theme->gitConnection)
                : $this->github;
            $sha = $client->latestCommitSha((string) $theme->repo_full_name, $ref);
        } catch (GitHubApiException|GitHubCredentialsException) {
            return null;
        }

        return is_string($sha) && ThemeRef::isCommit($sha) ? strtolower($sha) : null;
    }

    private function assertMutableTheme(Theme $theme): void
    {
        if ($theme->theme_id === ControlPlaneAgentContract::SYSTEM_THEME_ID) {
            throw new ThemeRolloutException(
                (string) __('agent.theme.system_theme_agent'),
            );
        }
    }

    private function runActivate(
        SiteThemeInstallation $installation,
        ?User $actor,
        ?string $ip,
    ): void {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            return;
        }

        $result = $this->healMissing($site, $theme, $actor, $ip, fn (): ThemeAgentResult => $this->agent->activateTheme($site, ['theme_id' => $theme->theme_id]));

        if ($result->isSyncLocked()) {
            $this->syncLocked($site, $theme, $actor, $ip, 'activate', $result);
        }

        // Inside an install too: a failed activation must not leave the row in
        // `installing` with an install_succeeded audit.
        if (! $result->ok) {
            $this->markError($installation, $site, $theme, $actor, $ip, 'theme.activate_failed', $result->safeMessage);

            throw new ThemeRolloutException($result->safeMessage);
        }

        SiteThemeInstallation::query()
            ->where('site_id', $site->id)
            ->where('id', '!=', $installation->id)
            ->update(['is_active' => false]);

        $installation->is_active = true;
        $installation->status = ThemeInstallationStatus::Active;
        $installation->last_error = null;
        $installation->save();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.activated',
            'after' => $this->auditSnapshot($installation->fresh() ?? $installation, $theme),
            'ip' => $ip,
        ]);
    }

    /**
     * Send the theme to the site again (install endpoint, pinned SHA). The row
     * keeps its activation state: an active theme is re-activated after install.
     */
    public function reinstall(SiteThemeInstallation $installation, ?User $actor, ?string $ip): void
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            throw new ThemeRolloutException('Installation is missing site or theme.');
        }

        $this->assertMutableTheme($theme);

        if (! $site->hasAgentSecret()) {
            throw new ThemeRolloutException((string) __('agent.needs_secret'));
        }

        $this->assertNoThemeJobRunning($installation);
        self::forgetInstallProgress($installation);

        $installation->status = ThemeInstallationStatus::Pending;
        $installation->last_error = null;
        $installation->save();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.reinstall_started',
            'after' => $this->auditSnapshot($installation, $theme),
            'ip' => $ip,
        ]);

        ThemeInstallJob::dispatch($installation->id, (bool) $installation->is_active, false, $actor?->id, $ip);
    }

    /**
     * Remove the theme from the site and drop the Plane row. The site's active
     * theme and the system theme are refused. A theme the site no longer has is
     * already gone. A CMS older than 1.2.38 has no remove route: only the Plane
     * row goes, and the outcome says the files stayed on the site.
     *
     * @return 'removed'|'already_gone'|'plane_only'
     */
    public function remove(SiteThemeInstallation $installation, ?User $actor, ?string $ip): string
    {
        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            $installation->delete();

            return 'already_gone';
        }

        if ($theme->theme_id === ControlPlaneAgentContract::SYSTEM_THEME_ID) {
            throw new ThemeRolloutException((string) __('agent.theme.protected'));
        }

        $reportedActive = $site->last_health_payload['active_theme_id'] ?? null;
        if ($theme->theme_id === $reportedActive || ($installation->is_active && $reportedActive === null)) {
            throw new ThemeRolloutException((string) __('agent.theme.active'));
        }

        $result = $this->agent->removeTheme($site, ['theme_id' => $theme->theme_id]);

        $outcome = match (true) {
            $result->ok => 'removed',
            $result->errorCode === 'theme_not_found' => 'already_gone',
            $result->httpStatus === 404 && $result->errorCode === null => 'plane_only',
            default => null,
        };

        if ($outcome === null) {
            $site->auditLogs()->create([
                'actor_user_id' => $actor?->id,
                'action' => 'theme.remove_failed',
                'after' => ['theme_id' => $theme->theme_id, 'error' => $result->safeMessage],
                'ip' => $ip,
            ]);

            throw new ThemeRolloutException($result->safeMessage);
        }

        $snapshot = $this->auditSnapshot($installation, $theme);
        $installation->delete();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.removed',
            'after' => array_merge($snapshot, ['outcome' => $outcome]),
            'ip' => $ip,
        ]);

        return $outcome;
    }

    /**
     * A site whose theme files are gone (volume reset, re-created app, DB wipe)
     * answers theme_not_found to update / activate / sync. Send the theme again
     * through the install endpoint and retry the call once, instead of leaving the
     * operator with an error only a hand-made re-assign clears.
     *
     * @param  callable(): ThemeAgentResult  $call
     */
    /**
     * Temporary hold (2026-12-08): the CMS content importer keys team members,
     * listings and appointment services by a unique slug, so every re-run adds
     * "-2", "-3" copies instead of updating. Until the CMS fix ships, a theme's
     * content is imported once per site (its first install) and only test sites
     * may sync again. OPS_THEME_CONTENT_RESYNC=on lifts the hold.
     */
    private function assertContentSyncAllowed(Site $site, Theme $theme): void
    {
        if (config('ops.themes.content_resync') === 'on' || self::isTestSite($site)) {
            return;
        }

        $imported = $site->auditLogs()
            ->whereIn('action', ['theme.assign_started', 'theme.sync_succeeded'])
            ->where('after->theme_id', $theme->theme_id)
            ->exists();

        if ($imported) {
            throw new ThemeRolloutException((string) __('sites.theme_flash.resync_on_hold'));
        }
    }

    public static function isTestSite(Site $site): bool
    {
        $host = strtolower((string) $site->primary_domain);

        return $site->slug === 'test' || str_ends_with($host, '.testdomain.tr');
    }

    private function healMissing(Site $site, Theme $theme, ?User $actor, ?string $ip, callable $call): ThemeAgentResult
    {
        $result = $call();

        if ($result->ok || $result->errorCode !== 'theme_not_found'
            || $theme->theme_id === ControlPlaneAgentContract::SYSTEM_THEME_ID) {
            return $result;
        }

        $installation = SiteThemeInstallation::query()
            ->where('site_id', $site->id)
            ->where('theme_id', $theme->id)
            ->first();
        if (! $installation instanceof SiteThemeInstallation) {
            return $result;
        }

        $install = $this->agent->installTheme($site, $this->themePayload($theme, $installation));

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $install->ok ? 'theme.reinstalled_missing' : 'theme.reinstall_missing_failed',
            'after' => [
                'theme_id' => $theme->theme_id,
                'ok' => $install->ok,
                'error' => $install->ok ? null : $install->safeMessage,
            ],
            'ip' => $ip,
        ]);

        if (! $install->ok) {
            return $install;
        }

        if ($install->sha !== null) {
            $installation->pinned_sha = $install->sha;
            $installation->save();
        }

        return $call();
    }

    /**
     * A queued install / update / deferred sync gave up after
     * THEME_SYNC_LOCK_MAX_RETRIES retries on a locked site: park the row in
     * error with a message that names the cause.
     */
    public function failAfterSyncLock(SiteThemeInstallation $installation, string $operation, int $attempts, ?User $actor, ?string $ip): void
    {
        self::forgetInstallProgress($installation);

        $installation->loadMissing(['site', 'theme']);
        $site = $installation->site;
        $theme = $installation->theme;

        if ($site === null || $theme === null) {
            return;
        }

        $installation->pending_sync_after_deploy = false;
        $this->markError(
            $installation,
            $site,
            $theme,
            $actor,
            $ip,
            self::SYNC_LOCK_FAILED_ACTIONS[$operation] ?? 'theme.sync_failed',
            (string) __('agent.theme.sync_locked_exhausted', [
                'attempts' => $attempts,
                'operation' => __('agent.theme.sync_lock_operations.'.$operation),
            ]),
        );
    }

    /**
     * Refuses a second assign / reinstall while this installation's install,
     * update or rollback job is queued, running or waiting on a sync lock (its
     * unique lock is held, whatever the row's status says): the unique job would
     * drop the new dispatch, yet the audit would say it started.
     */
    private function assertNoThemeJobRunning(SiteThemeInstallation $installation): void
    {
        $this->releaseStaleJobLocks($installation);
        $this->assertNoRollbackPending($installation);

        foreach ([new ThemeInstallJob($installation->id), new ThemeUpdateJob($installation->id)] as $job) {
            if (self::uniqueLockHeld($job)) {
                throw new ThemeRolloutException((string) __('sites.theme_flash.job_busy'));
            }
        }
    }

    /**
     * A storefront rollback is waiting for the site's sync lock: a new update,
     * sync or assign would be undone by it (or undo it), so refuse until it ran.
     */
    private function assertNoRollbackPending(SiteThemeInstallation $installation): void
    {
        if (self::uniqueLockHeld(new ThemeRollbackJob($installation->id, 'files'))) {
            throw new ThemeRolloutException((string) __('sites.theme_flash.rollback_pending'));
        }
    }

    /**
     * A job killed without failed() (worker lost, process OOM) keeps its unique
     * lock for uniqueFor (40 min). A row still installing / updating that no
     * attempt touched for 2 × retry_after has no live job behind it: free the
     * install and update locks so the operator can start again.
     */
    private function releaseStaleJobLocks(SiteThemeInstallation $installation): void
    {
        if (! in_array($installation->status, [ThemeInstallationStatus::Installing, ThemeInstallationStatus::Updating], true)) {
            return;
        }

        $connection = (string) config('queue.default');
        $staleAfter = max(300, 2 * (int) config('queue.connections.'.$connection.'.retry_after', 90));
        if ($installation->updated_at === null || $installation->updated_at->gt(now()->subSeconds($staleAfter))) {
            return;
        }

        $released = [];
        foreach ([new ThemeInstallJob($installation->id), new ThemeUpdateJob($installation->id)] as $job) {
            if (self::uniqueLockHeld($job)) {
                Cache::lock(UniqueLock::getKey($job))->forceRelease();
                $released[] = class_basename($job);
            }
        }

        if ($released === []) {
            return;
        }

        Log::warning('Released a stale theme job lock', [
            'installation_id' => $installation->id,
            'jobs' => $released,
            'updated_at' => $installation->updated_at->toIso8601String(),
        ]);

        $installation->site?->auditLogs()->create([
            'actor_user_id' => null,
            'action' => 'theme.job_lock_released_stale',
            'after' => [
                'theme_id' => $installation->theme?->theme_id,
                'status' => $installation->status->value,
                'jobs' => $released,
                'stale_after_seconds' => $staleAfter,
            ],
            'ip' => null,
        ]);
    }

    private static function uniqueLockHeld(object $job): bool
    {
        $probe = Cache::lock(UniqueLock::getKey($job), 1);
        if (! $probe->get()) {
            return true;
        }
        $probe->release();

        return false;
    }

    /**
     * Steps of a queued install that already ran ('install', 'activate'), so a
     * sync-lock retry continues from there.
     *
     * @return list<string>
     */
    private static function installProgress(SiteThemeInstallation $installation): array
    {
        $steps = Cache::get(self::INSTALL_PROGRESS_KEY.$installation->id, []);

        return is_array($steps) ? array_values(array_filter($steps, 'is_string')) : [];
    }

    /**
     * @param  list<string>  $progress
     * @return list<string>
     */
    private static function rememberInstallStep(SiteThemeInstallation $installation, array $progress, string $step): array
    {
        $progress[] = $step;
        Cache::put(self::INSTALL_PROGRESS_KEY.$installation->id, $progress, self::INSTALL_PROGRESS_TTL);

        return $progress;
    }

    private static function forgetInstallProgress(SiteThemeInstallation $installation): void
    {
        self::clearInstallProgress((string) $installation->id);
    }

    /** ThemeInstallJob::failed() drops what a dead install left behind. */
    public static function clearInstallProgress(string $installationId): void
    {
        Cache::forget(self::INSTALL_PROGRESS_KEY.$installationId);
    }

    /**
     * Audits the lock (list_site_activity `theme.sync_locked`) and stops the
     * current operation without touching the installation row.
     *
     * @param  'install'|'update'|'activate'|'sync'|'rollback_files'|'rollback_sync'  $operation
     *
     * @throws ThemeSyncLockedException always
     */
    private function syncLocked(Site $site, Theme $theme, ?User $actor, ?string $ip, string $operation, ThemeAgentResult $result): never
    {
        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => 'theme.sync_locked',
            'after' => [
                'theme_id' => $theme->theme_id,
                'operation' => $operation,
                'http_status' => $result->httpStatus,
                'retryable' => $result->retryable,
            ],
            'ip' => $ip,
        ]);

        throw new ThemeSyncLockedException($result->safeMessage, $operation);
    }

    private function markError(
        SiteThemeInstallation $installation,
        Site $site,
        Theme $theme,
        ?User $actor,
        ?string $ip,
        string $action,
        string $safeMessage,
    ): void {
        $installation->status = ThemeInstallationStatus::Error;
        $installation->last_error = $safeMessage;
        $installation->save();

        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'after' => [
                'theme_id' => $theme->theme_id,
                'error' => $safeMessage,
            ],
            'ip' => $ip,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSnapshot(SiteThemeInstallation $installation, Theme $theme): array
    {
        return [
            'theme_id' => $theme->theme_id,
            'repo_full_name' => $theme->repo_full_name,
            'ref' => $installation->ref,
            'pinned_sha' => $installation->pinned_sha,
            'is_active' => $installation->is_active,
            'auto_update' => $installation->auto_update,
            'status' => $installation->status instanceof ThemeInstallationStatus
                ? $installation->status->value
                : $installation->status,
        ];
    }
}
