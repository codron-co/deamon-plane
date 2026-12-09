<?php

namespace App\Jobs;

use App\Enums\ThemeInstallationStatus;
use App\Jobs\Concerns\RetriesThemeSyncLock;
use App\Models\SiteThemeInstallation;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Themes\ThemeRolloutService;
use App\Services\Themes\ThemeSyncLockedException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ThemeInstallJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    use RetriesThemeSyncLock;

    /** First try plus the sync-lock retries; see RetriesThemeSyncLock. */
    public int $tries = ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES + 1;

    /** Any thrown error fails the job at once (only a sync lock is retried). */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 120;

    /** Outlasts the worst case: 11 runs × 120 s timeout + 10 × 60 s waits ≈ 1920 s. */
    public int $uniqueFor = 2400;

    public function __construct(
        public readonly string $installationId,
        public readonly bool $activate = false,
        public readonly bool $sync = false,
        public readonly ?int $actorUserId = null,
        public readonly ?string $ip = null,
    ) {}

    public function uniqueId(): string
    {
        return 'theme-install-'.$this->installationId;
    }

    public function handle(ThemeRolloutService $rollout): void
    {
        if ($this->failUnexpectedRetry()) {
            return;
        }

        $installation = SiteThemeInstallation::query()->find($this->installationId);
        if ($installation === null) {
            return;
        }

        $actor = $this->actorUserId !== null
            ? User::query()->find($this->actorUserId)
            : null;

        try {
            $rollout->performInstall($installation, $this->activate, $this->sync, $actor, $this->ip);
            $this->forgetSyncLockRetries();
        } catch (ThemeSyncLockedException $locked) {
            // CMS 409 theme_sync_locked: nothing changed on the site; ask again later.
            $attempts = $this->syncLockAttempts();
            if (! $this->releaseForSyncLock()) {
                $rollout->failAfterSyncLock($installation, $locked->operation, $attempts, $actor, $this->ip);
            }
        }
    }

    /**
     * Timeout, an unexpected error or exhausted attempts left the installation
     * mid-way; mark it so the operator sees it and it can be retried (audit P09).
     * A sync-locked job that runs out of retries is marked by failAfterSyncLock.
     */
    public function failed(?Throwable $exception): void
    {
        ThemeRolloutService::clearInstallProgress($this->installationId);
        $this->forgetSyncLockRetries();

        $installation = SiteThemeInstallation::query()->find($this->installationId);
        if ($installation === null || ! in_array($installation->status, [ThemeInstallationStatus::Installing, ThemeInstallationStatus::Updating], true)) {
            return;
        }

        $installation->status = ThemeInstallationStatus::Error;
        $installation->last_error = __('sites.errors.job_stopped');
        $installation->save();

        $installation->site?->auditLogs()->create([
            'actor_user_id' => null,
            'action' => 'theme.job_stopped',
            'after' => ['installation_id' => $installation->id],
            'ip' => null,
        ]);
    }
}
