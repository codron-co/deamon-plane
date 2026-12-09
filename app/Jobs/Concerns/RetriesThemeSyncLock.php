<?php

namespace App\Jobs\Concerns;

use App\Services\Agent\ControlPlaneAgentContract;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * A theme job that met CMS 409 `theme_sync_locked` puts itself back on the queue
 * instead of failing: every THEME_SYNC_LOCK_RETRY_SECONDS, at most
 * THEME_SYNC_LOCK_MAX_RETRIES times. release() keeps the job's unique lock, so a
 * second dispatch for the same installation does not pile up behind it.
 *
 * The using job sets `$tries = THEME_SYNC_LOCK_MAX_RETRIES + 1`, `$maxExceptions = 1`
 * (any thrown error still fails at once), `$failOnTimeout = true` and calls
 * failUnexpectedRetry() first in handle(): the lock deferrals are counted in the
 * cache, so an attempt the lock did not cause (worker killed mid-run, job
 * reserved past retry_after) fails like the old `$tries = 1` instead of silently
 * running again.
 */
trait RetriesThemeSyncLock
{
    /**
     * @return bool true when this attempt is not a sync-lock retry and the job was failed
     */
    protected function failUnexpectedRetry(): bool
    {
        if ($this->attempts() <= 1) {
            Cache::forget($this->syncLockRetryKey());

            return false;
        }

        if ($this->attempts() <= 1 + $this->syncLockRetries()) {
            return false;
        }

        $this->fail(new RuntimeException('Theme job ran again without a sync-lock release (worker stopped mid-run).'));

        return true;
    }

    /**
     * @return bool true when the job was released for a later attempt
     */
    protected function releaseForSyncLock(): bool
    {
        $retries = $this->syncLockRetries();
        if ($retries >= ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES) {
            Cache::forget($this->syncLockRetryKey());

            return false;
        }

        Cache::put($this->syncLockRetryKey(), $retries + 1, $this->uniqueFor);
        $this->release(ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS);

        return true;
    }

    /** Attempts made so far, for the exhausted message. */
    protected function syncLockAttempts(): int
    {
        return $this->syncLockRetries() + 1;
    }

    protected function forgetSyncLockRetries(): void
    {
        Cache::forget($this->syncLockRetryKey());
    }

    private function syncLockRetries(): int
    {
        return (int) Cache::get($this->syncLockRetryKey(), 0);
    }

    private function syncLockRetryKey(): string
    {
        return 'theme-sync-lock-retries:'.$this->uniqueId();
    }
}
