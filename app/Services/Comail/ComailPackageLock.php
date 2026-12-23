<?php

namespace App\Services\Comail;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One package check + write at a time per site: without it two requests both see the last free
 * place and both take it. The site is the one that owns the domain (its package is counted).
 *
 * Not re-entrant: take it where the check and the write are, never around code that takes it
 * itself. Read what the check counts inside the lock (ComailDirectory::forget()).
 */
final class ComailPackageLock
{
    /** Longer than any single write to mailcow; a killed worker frees the site after this. */
    private const SECONDS = 120;

    /** A bulk change of up to 100 mailboxes. */
    public const BULK_SECONDS = 300;

    /**
     * @template T
     *
     * @param  string|list<string>  $siteIds  several are taken in one fixed order, so two callers cannot block each other
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws ComailException `busy` when another change of the site is still running
     */
    public function run(string|array $siteIds, Closure $work, int $seconds = self::SECONDS): mixed
    {
        $siteIds = array_values(array_unique((array) $siteIds));
        sort($siteIds);
        /** @var list<Lock> $held */
        $held = [];

        try {
            foreach ($siteIds as $siteId) {
                $lock = Cache::lock(self::key($siteId), $seconds);
                try {
                    $lock->block((int) config('ops.comail.lock_wait_seconds', 5));
                } catch (LockTimeoutException) {
                    throw new ComailException('busy', 'Bu hesapta başka bir değişiklik sürüyor. Birkaç saniye sonra tekrar deneyin.', 409);
                }
                $held[] = $lock;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $lock) {
                $lock->release();
            }
        }
    }

    public static function key(string $siteId): string
    {
        return 'comail-package:'.$siteId;
    }
}
