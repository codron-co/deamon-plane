<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesThemeSyncLock;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Themes\ThemeRolloutException;
use App\Services\Themes\ThemeRolloutService;
use App\Services\Themes\ThemeSyncLockedException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ThemeSyncAfterDeployJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;
    use RetriesThemeSyncLock;

    /** First try plus the sync-lock retries; see RetriesThemeSyncLock. */
    public int $tries = ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES + 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 120;

    /** Outlasts the worst case: 11 runs × 120 s timeout + 10 × 60 s waits ≈ 1920 s. */
    public int $uniqueFor = 2400;

    public function __construct(
        public readonly string $siteId,
    ) {}

    public function uniqueId(): string
    {
        return 'theme-sync-after-deploy-'.$this->siteId;
    }

    public function handle(ThemeRolloutService $rollout): void
    {
        if ($this->failUnexpectedRetry()) {
            return;
        }

        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }

        $installations = SiteThemeInstallation::query()
            ->where('site_id', $site->id)
            ->where('pending_sync_after_deploy', true)
            ->get();

        if ($installations->isEmpty()) {
            return;
        }

        // Another Coolify build may still be open for this site; keep the flag for a later finish.
        if ($this->siteHasOpenDeployment($site->id)) {
            return;
        }

        $locked = [];

        foreach ($installations as $installation) {
            try {
                $rollout->syncNow($installation, null, null);
            } catch (ThemeSyncLockedException) {
                // The pending flag stays set: the next attempt picks this row up again.
                $locked[] = $installation;
            } catch (ThemeRolloutException $exception) {
                Log::warning('Deferred theme sync after deploy failed', [
                    'site_id' => $site->id,
                    'installation_id' => $installation->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($locked === []) {
            $this->forgetSyncLockRetries();

            return;
        }

        $attempts = $this->syncLockAttempts();
        if ($this->releaseForSyncLock()) {
            return;
        }

        foreach ($locked as $installation) {
            $rollout->failAfterSyncLock($installation, 'sync', $attempts, null, null);
        }
    }

    /**
     * Failed or cancelled deploys drop the deferred sync; operators must Sync again explicitly.
     */
    public static function clearPendingForSite(string $siteId): void
    {
        SiteThemeInstallation::query()
            ->where('site_id', $siteId)
            ->where('pending_sync_after_deploy', true)
            ->update(['pending_sync_after_deploy' => false]);
    }

    private function siteHasOpenDeployment(string $siteId): bool
    {
        return Deployment::query()
            ->where('site_id', $siteId)
            ->whereNull('finished_at')
            ->exists();
    }
}
