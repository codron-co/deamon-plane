<?php

namespace App\Jobs;

use App\Enums\ThemeInstallationStatus;
use App\Jobs\Concerns\RetriesThemeSyncLock;
use App\Models\SiteThemeInstallation;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Themes\ThemeRolloutException;
use App\Services\Themes\ThemeRolloutService;
use App\Services\Themes\ThemeSyncLockedException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The storefront broke after an update or sync and the automatic rollback met
 * CMS 409 theme_sync_locked. Ask again, with the same limit as the other theme
 * jobs, so the broken change does not stay live.
 */
class ThemeRollbackJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    use RetriesThemeSyncLock;

    public int $tries = ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES + 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 120;

    public int $uniqueFor = 2400;

    /**
     * The state the rollback was decided on. A later update or sync changed the
     * row in the meantime: undoing then would break a newer, healthy change.
     *
     * @param  'files'|'sync'  $change
     * @param  string|null  $expectedSha  files: the broken commit still installed
     * @param  string|null  $targetSha  files: the commit to go back to
     * @param  string|null  $taskId  sync: the sync task to undo
     */
    public function __construct(
        public readonly string $installationId,
        public readonly string $change,
        public readonly string $pages = '',
        public readonly ?string $expectedSha = null,
        public readonly ?string $targetSha = null,
        public readonly ?string $taskId = null,
    ) {}

    public function uniqueId(): string
    {
        return 'theme-rollback-'.$this->installationId;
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

        if ($this->isStale($installation)) {
            $this->forgetSyncLockRetries();
            $installation->site?->auditLogs()->create([
                'actor_user_id' => null,
                'action' => 'theme.rollback_skipped_stale',
                'after' => [
                    'theme_id' => $installation->theme?->theme_id,
                    'change' => $this->change,
                    'expected_sha' => $this->expectedSha,
                    'target_sha' => $this->targetSha,
                    'expected_task_id' => $this->taskId,
                    'pinned_sha' => $installation->pinned_sha,
                    'previous_pinned_sha' => $installation->previous_pinned_sha,
                    'last_sync_task_id' => $installation->last_sync_task_id,
                ],
                'ip' => null,
            ]);

            return;
        }

        try {
            if ($this->change === 'files') {
                $rollout->rollbackThemeFiles($installation, null, null);
            } else {
                $rollout->rollbackLastSync($installation, null, null);
            }
        } catch (ThemeSyncLockedException $locked) {
            $attempts = $this->syncLockAttempts();
            if (! $this->releaseForSyncLock()) {
                $rollout->failAfterSyncLock($installation, $locked->operation, $attempts, null, null);
            }

            return;
        } catch (ThemeRolloutException) {
            // The rollback's own audit row names why; the smoke failure still stands.
            $this->forgetSyncLockRetries();

            return;
        }

        $this->forgetSyncLockRetries();

        // The change is undone, but the row keeps saying why it was.
        $installation->refresh();
        $installation->status = ThemeInstallationStatus::Error;
        $installation->last_error = (string) __('sites.theme_flash.smoke_rolled_back_'.$this->change, ['pages' => $this->pages]);
        $installation->save();
    }

    private function isStale(SiteThemeInstallation $installation): bool
    {
        if ($this->change === 'files') {
            return $this->expectedSha === null
                || (string) $installation->pinned_sha !== $this->expectedSha
                || (string) $installation->previous_pinned_sha !== (string) $this->targetSha;
        }

        return $this->taskId === null || (string) $installation->last_sync_task_id !== $this->taskId;
    }
}
