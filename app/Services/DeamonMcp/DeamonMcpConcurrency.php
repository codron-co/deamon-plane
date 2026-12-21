<?php

namespace App\Services\DeamonMcp;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Counting semaphore over atomic cache locks: a gateway call holds one slot of its connection
 * and one global slot while it waits on the site. Plane has few PHP workers, shared with the
 * panel and the site agents; a slow site must not take them all. Slots expire on their own
 * (crashed worker) after SLOT_TTL_SECONDS, longer than the worst-case request.
 */
final class DeamonMcpConcurrency
{
    public const PER_CONNECTION = 2;

    public const GLOBAL = 4;

    public const SLOT_TTL_SECONDS = 45;

    /**
     * @return list<Lock>|'connection'|'global' the held slots, or which pool is full
     */
    public function acquire(string $connectionId): array|string
    {
        $connection = $this->slot('deamon-mcp-inflight:connection:'.$connectionId, self::PER_CONNECTION);
        if ($connection === null) {
            return 'connection';
        }

        $global = $this->slot('deamon-mcp-inflight:global', self::GLOBAL);
        if ($global === null) {
            $connection->release();

            return 'global';
        }

        return [$connection, $global];
    }

    /**
     * @param  list<Lock>  $slots
     */
    public function release(array $slots): void
    {
        foreach ($slots as $slot) {
            $slot->release();
        }
    }

    private function slot(string $prefix, int $size): ?Lock
    {
        for ($i = 0; $i < $size; $i++) {
            $lock = Cache::lock($prefix.':'.$i, self::SLOT_TTL_SECONDS);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
