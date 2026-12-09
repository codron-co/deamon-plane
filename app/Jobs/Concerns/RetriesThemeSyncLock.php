<?php

namespace App\Jobs\Concerns;

use App\Services\Agent\ControlPlaneAgentContract;

/**
 * A theme job that met CMS 409 `theme_sync_locked` puts itself back on the queue
 * instead of failing: every THEME_SYNC_LOCK_RETRY_SECONDS, at most
 * THEME_SYNC_LOCK_MAX_RETRIES times. release() keeps the job's unique lock, so a
 * second dispatch for the same installation does not pile up behind it.
 *
 * The using job sets `$tries = THEME_SYNC_LOCK_MAX_RETRIES + 1`, `$maxExceptions = 1`
 * (any thrown error still fails at once, as with the old `$tries = 1`) and
 * `$failOnTimeout = true`.
 */
trait RetriesThemeSyncLock
{
    /**
     * @return bool true when the job was released for a later attempt
     */
    protected function releaseForSyncLock(): bool
    {
        if ($this->attempts() > ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES) {
            return false;
        }

        $this->release(ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS);

        return true;
    }
}
