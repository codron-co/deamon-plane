<?php

namespace App\Services\MailCustomers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * How many wrong mailbox passwords Plane may send to the mail server. mailcow bans an address at the
 * 10th failure, and Plane's address is also that of the customer sites on the same server: a ban
 * would cut their mail. So all visitors together stay far below it.
 *
 * mailcow forgets failures only after 10 minutes without any, so "N in 10 minutes" would not do: one
 * failure every 9 minutes gets banned as well. Here, too, the count starts over only after a quiet
 * time, a little longer than mailcow's. One attempt is kept for networks somebody signed in from
 * lately, so guessing from outside cannot use up all.
 */
final class MailboxLoginBudget
{
    public const QUIET_SECONDS = 660;

    public const TOTAL = 4;

    public const UNKNOWN_NETWORKS = 3;

    private const KEY = 'mail-portal:mailbox-attempts';

    /**
     * Books an attempt before it is made; null when none is left.
     */
    public function take(bool $knownNetwork): ?string
    {
        return $this->locked(function (array $attempts) use ($knownNetwork): array {
            if (count($attempts) >= ($knownNetwork ? self::TOTAL : self::UNKNOWN_NETWORKS)) {
                return [$attempts, null];
            }
            $id = Str::random(16);

            return [$attempts + [$id => now()->getTimestamp()], $id];
        });
    }

    /**
     * The password was right: the mail server counts nothing either.
     */
    public function giveBack(string $id): void
    {
        $this->locked(static function (array $attempts) use ($id): array {
            unset($attempts[$id]);

            return [$attempts, null];
        });
    }

    /**
     * @param  callable(array<string, int>): array{array<string, int>, ?string}  $change
     */
    private function locked(callable $change): ?string
    {
        return Cache::lock(self::KEY.':lock', 5)->block(3, static function () use ($change): ?string {
            $attempts = array_map(intval(...), (array) Cache::get(self::KEY, []));
            if ($attempts !== [] && max($attempts) <= now()->getTimestamp() - self::QUIET_SECONDS) {
                $attempts = [];
            }
            [$attempts, $result] = $change($attempts);
            Cache::put(self::KEY, $attempts, self::QUIET_SECONDS + 60);

            return $result;
        });
    }
}
