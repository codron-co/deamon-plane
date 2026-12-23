<?php

namespace App\Services\MailCustomers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * How many wrong mailbox passwords Plane may send to the mail server. mailcow bans an address after
 * 10 failures in 10 minutes, and Plane's address is also that of the customer sites on the same
 * server: a ban would cut their mail. So all visitors together stay far below it.
 *
 * A sliding window, because a fixed one lets twice the limit through around its edge. One attempt is
 * kept for networks somebody signed in from lately, so guessing from outside cannot use up all.
 */
final class MailboxLoginBudget
{
    public const WINDOW_SECONDS = 600;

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
            $since = now()->getTimestamp() - self::WINDOW_SECONDS;
            $attempts = array_filter((array) Cache::get(self::KEY, []), static fn (mixed $at): bool => (int) $at > $since);
            [$attempts, $result] = $change($attempts);
            Cache::put(self::KEY, $attempts, self::WINDOW_SECONDS);

            return $result;
        });
    }
}
