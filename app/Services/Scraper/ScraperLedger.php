<?php

namespace App\Services\Scraper;

use App\Models\ScraperCreditPack;
use App\Models\ScraperLedgerEntry;
use App\Models\ScraperReservation;
use App\Models\ScraperWallet;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Scraping credit wallet and ledger (docs/modules/scraper-credits.md).
 *
 * Buckets, consumed in this order: free (monthly credits + monthly place cap, every
 * site) → package (monthly) → add-on packs (soonest-expiring first). Nothing rolls
 * over. Every balance change runs in a transaction on the locked wallet row and
 * writes one ledger row.
 */
final class ScraperLedger
{
    public const ACTOR_WORKER = 'worker';

    public const ACTOR_SYSTEM = 'system';

    public static function userActor(?int $userId): string
    {
        return $userId !== null ? 'user:'.$userId : self::ACTOR_SYSTEM;
    }

    /** The site's wallet, created on first use (free package, period starting now). */
    public function wallet(Site $site): ScraperWallet
    {
        $wallet = ScraperWallet::query()->where('site_id', $site->id)->first();
        if ($wallet instanceof ScraperWallet) {
            return $wallet;
        }

        try {
            return DB::transaction(function () use ($site): ScraperWallet {
                $start = CarbonImmutable::now();
                $wallet = ScraperWallet::query()->create([
                    'site_id' => $site->id,
                    'package' => ScraperPackages::FREE,
                    'period_start' => $start,
                    'period_end' => $start->addMonthNoOverflow(),
                    'free_period_start' => $start,
                    'package_credits_left' => 0,
                    'free_credits_left' => ScraperPackages::freeCredits(),
                    'free_places_left' => ScraperPackages::freePlaces(),
                ]);
                $this->entry($wallet, 'grant', ScraperPackages::freeCredits(), ScraperPackages::freePlaces(), self::ACTOR_SYSTEM, [
                    'bucket' => 'free',
                    'reason' => 'wallet_opened',
                ]);

                return $wallet;
            });
        } catch (UniqueConstraintViolationException) {
            return ScraperWallet::query()->where('site_id', $site->id)->firstOrFail();
        }
    }

    /**
     * Holds credits for one worker run. All or nothing: a short balance throws
     * insufficient_credits (402) and changes nothing. A second call for the same
     * open run_ref with the same amounts returns the existing reservation.
     */
    public function reserve(Site $site, string $runRef, int $credits, int $places): ScraperReservation
    {
        $walletId = $this->wallet($site)->id;

        return DB::transaction(function () use ($walletId, $runRef, $credits, $places): ScraperReservation {
            $wallet = $this->lockWallet($walletId);
            $this->renewLocked($wallet);

            $open = ScraperReservation::query()
                ->where('scraper_wallet_id', $wallet->id)
                ->where('run_ref', $runRef)
                ->where('status', ScraperReservation::STATUS_RESERVED)
                ->lockForUpdate()
                ->first();
            if ($open instanceof ScraperReservation) {
                if ($open->credits === $credits && $open->places === $places) {
                    return $open;
                }

                throw new ScraperException('run_already_reserved', 'This run already holds a reservation with other amounts.', 409);
            }

            $allocation = $this->allocate($wallet, $credits, $places);
            if ($allocation['short'] > 0) {
                throw ScraperException::insufficient($this->balanceOf($wallet));
            }

            $this->take($wallet, $allocation);

            $reservation = ScraperReservation::query()->create([
                'scraper_wallet_id' => $wallet->id,
                'run_ref' => $runRef,
                'credits' => $credits,
                'places' => $places,
                'allocation' => $this->allocationRecord($allocation),
                'period_start' => $wallet->period_start,
                'free_period_start' => $wallet->free_period_start ?? $wallet->period_start,
                'status' => ScraperReservation::STATUS_RESERVED,
            ]);

            $this->entry($wallet, 'reserve', -$credits, -$allocation['free_places'], self::ACTOR_WORKER, [
                'requested_places' => $places,
                'allocation' => $this->allocationRecord($allocation),
            ], $runRef, $reservation->id);

            return $reservation;
        });
    }

    /**
     * Charges the delivered amount (capped at the reservation) and refunds the rest
     * to the buckets that paid, last-consumed first. Settling twice answers the
     * first result again.
     *
     * A reservation the stale sweep already refunded (status expired) is still
     * settled: the used amount is charged again from the current buckets
     * (late_settle). What the wallet cannot cover without going negative is recorded
     * as shortfall instead of failing, so delivered results are never free.
     *
     * @return array{status: string, refunded: int, charged: int, shortfall: int, already: bool}
     */
    public function settle(string $reservationId, int $credits, int $places): array
    {
        return DB::transaction(function () use ($reservationId, $credits, $places): array {
            $reservation = $this->lockReservation($reservationId);
            if ($reservation->status === ScraperReservation::STATUS_SETTLED) {
                return $this->settleResult($reservation, true);
            }
            if ($reservation->status === ScraperReservation::STATUS_LATE_SETTLED) {
                return $this->settleResult($reservation, true);
            }
            if ($reservation->status === ScraperReservation::STATUS_EXPIRED) {
                return $this->lateSettle($reservation, $credits, $places);
            }
            if ($reservation->status !== ScraperReservation::STATUS_RESERVED) {
                throw new ScraperException('reservation_closed', 'The reservation was already released.', 409);
            }

            $wallet = $this->lockWallet($reservation->scraper_wallet_id);
            $this->renewLocked($wallet);

            $usedCredits = min(max(0, $credits), $reservation->credits);
            $usedPlaces = min(max(0, $places), $reservation->places);
            $refund = $this->refundFor($reservation, $usedCredits, $usedPlaces);
            [$credited, $creditedPlaces, $forfeited] = $this->giveBack($wallet, $reservation, $refund);

            $reservation->forceFill([
                'status' => ScraperReservation::STATUS_SETTLED,
                'used_credits' => $usedCredits,
                'used_places' => $usedPlaces,
                'refunded' => $credited,
                'closed_at' => now(),
            ])->save();

            $meta = ['used_credits' => $usedCredits, 'used_places' => $usedPlaces];
            if ($credits > $reservation->credits || $places > $reservation->places) {
                $meta['over_reported'] = ['credits' => $credits, 'places' => $places];
            }
            if ($forfeited > 0) {
                $meta['forfeited'] = $forfeited;
            }
            $this->entry($wallet, 'settle', $credited, $creditedPlaces, self::ACTOR_WORKER, $meta, $reservation->run_ref, $reservation->id);

            return $this->settleResult($reservation, false);
        });
    }

    /**
     * Settle after the stale sweep: charges the used amount (capped at the reservation)
     * from the current buckets in consumption order. Never goes negative; the part
     * that cannot be covered is kept as shortfall. Caller holds the reservation lock.
     *
     * @return array{status: string, refunded: int, charged: int, shortfall: int, already: bool}
     */
    private function lateSettle(ScraperReservation $reservation, int $credits, int $places): array
    {
        $wallet = $this->lockWallet($reservation->scraper_wallet_id);
        $this->renewLocked($wallet);

        $usedCredits = min(max(0, $credits), $reservation->credits);
        $usedPlaces = min(max(0, $places), $reservation->places);

        $allocation = $this->allocate($wallet, $usedCredits, $usedPlaces);
        $this->take($wallet, $allocation);
        $shortfall = (int) $allocation['short'];
        $charged = $usedCredits - $shortfall;

        $reservation->forceFill([
            'status' => ScraperReservation::STATUS_LATE_SETTLED,
            'used_credits' => $usedCredits,
            'used_places' => $usedPlaces,
            'shortfall' => $shortfall,
            'closed_at' => now(),
        ])->save();

        $meta = [
            'used_credits' => $usedCredits,
            'used_places' => $usedPlaces,
            'reason' => 'reservation_expired',
            'allocation' => $this->allocationRecord($allocation),
        ];
        if ($credits > $reservation->credits || $places > $reservation->places) {
            $meta['over_reported'] = ['credits' => $credits, 'places' => $places];
        }
        if ($shortfall > 0) {
            $meta['shortfall'] = $shortfall;
        }
        $this->entry($wallet, 'late_settle', -$charged, -$allocation['free_places'], self::ACTOR_WORKER, $meta, $reservation->run_ref, $reservation->id);

        return $this->settleResult($reservation, false);
    }

    /**
     * @return array{status: string, refunded: int, charged: int, shortfall: int, already: bool}
     */
    private function settleResult(ScraperReservation $reservation, bool $already): array
    {
        $late = $reservation->status === ScraperReservation::STATUS_LATE_SETTLED;
        $shortfall = $late ? (int) $reservation->shortfall : 0;

        return [
            'status' => $late ? 'late_settled' : 'settled',
            'refunded' => $late ? 0 : (int) $reservation->refunded,
            'charged' => (int) $reservation->used_credits - $shortfall,
            'shortfall' => $shortfall,
            'already' => $already,
        ];
    }

    /**
     * Gives every reserved credit back (worker cancel, failed run, or the stale sweep).
     * Releasing a closed reservation is a no-op.
     *
     * @param  array<string, mixed>  $meta
     */
    public function release(string $reservationId, string $actor = self::ACTOR_WORKER, bool $stale = false, array $meta = []): int
    {
        return DB::transaction(function () use ($reservationId, $actor, $stale, $meta): int {
            $reservation = $this->lockReservation($reservationId);
            if ($reservation->status !== ScraperReservation::STATUS_RESERVED) {
                return 0;
            }

            $wallet = $this->lockWallet($reservation->scraper_wallet_id);
            $this->renewLocked($wallet);

            $refund = $this->refundFor($reservation, 0, 0);
            [$credited, $creditedPlaces, $forfeited] = $this->giveBack($wallet, $reservation, $refund);

            $reservation->forceFill([
                'status' => $stale ? ScraperReservation::STATUS_EXPIRED : ScraperReservation::STATUS_RELEASED,
                'used_credits' => 0,
                'used_places' => 0,
                'refunded' => $credited,
                'closed_at' => now(),
            ])->save();

            if ($stale) {
                $meta['reason'] = 'stale';
            }
            if ($forfeited > 0) {
                $meta['forfeited'] = $forfeited;
            }
            $this->entry($wallet, 'release', $credited, $creditedPlaces, $actor, $meta, $reservation->run_ref, $reservation->id);

            return $credited;
        });
    }

    /**
     * Worker balance shape: {package, period_end, credits_left, free:{credits_left, places_left}}
     * plus the bucket split. credits_left is everything usable now (free + package + packs).
     *
     * @return array<string, mixed>
     */
    public function balance(Site $site): array
    {
        $walletId = $this->wallet($site)->id;

        return DB::transaction(function () use ($walletId): array {
            $wallet = $this->lockWallet($walletId);
            $this->renewLocked($wallet);

            return $this->balanceOf($wallet);
        });
    }

    /**
     * Switches the package and starts a new period now with the package's full credits.
     * Leftover package credits expire. The free buckets are not reset (they renew at
     * the new period end) and keep their own period key (free_period_start), so a
     * reservation's free credits / businesses are still refunded after the switch.
     * Same package without $restart changes nothing.
     */
    public function setPackage(Site $site, string $package, string $actor, ?string $reason = null, bool $restart = false): ScraperWallet
    {
        if (! ScraperPackages::exists($package)) {
            throw new ScraperException('unknown_package', 'Unknown scraping package.');
        }

        $walletId = $this->wallet($site)->id;

        return DB::transaction(function () use ($walletId, $package, $actor, $reason, $restart): ScraperWallet {
            $wallet = $this->lockWallet($walletId);
            $this->renewLocked($wallet);

            if ($wallet->package === $package && ! $restart) {
                return $wallet;
            }

            $from = $wallet->package;
            if ($wallet->package_credits_left > 0) {
                $this->entry($wallet, 'expire', -$wallet->package_credits_left, 0, $actor, [
                    'bucket' => 'package',
                    'reason' => 'package_changed',
                    'package' => $from,
                ]);
            }

            $start = CarbonImmutable::now();
            $credits = ScraperPackages::credits($package);
            $wallet->forceFill([
                'package' => $package,
                'period_start' => $start,
                'period_end' => $start->addMonthNoOverflow(),
                'package_credits_left' => $credits,
            ])->save();

            $this->entry($wallet, 'grant', $credits, 0, $actor, array_filter([
                'bucket' => 'package',
                'package' => $package,
                'from' => $from,
                'reason' => $reason,
            ], static fn (mixed $value): bool => $value !== null));

            return $wallet;
        });
    }

    /**
     * Adds a credit pack: an add-on purchase (ledger `purchase`) or a manual grant
     * (ledger `grant`). Both expire after $days.
     */
    public function grantPack(Site $site, int $credits, int $days, string $source, ?int $userId, string $reason): ScraperCreditPack
    {
        if ($credits < 1) {
            throw new ScraperException('invalid_credits', 'Credits must be positive.');
        }

        $walletId = $this->wallet($site)->id;

        return DB::transaction(function () use ($walletId, $credits, $days, $source, $userId, $reason): ScraperCreditPack {
            $wallet = $this->lockWallet($walletId);
            $this->renewLocked($wallet);

            $pack = $wallet->packs()->create([
                'source' => $source === ScraperCreditPack::SOURCE_PURCHASE ? ScraperCreditPack::SOURCE_PURCHASE : ScraperCreditPack::SOURCE_GRANT,
                'credits_total' => $credits,
                'credits_left' => $credits,
                'expires_at' => CarbonImmutable::now()->addDays(max(1, $days)),
                'granted_by' => $userId,
                'reason' => mb_substr($reason, 0, 255),
            ]);

            $this->entry($wallet, $pack->source === ScraperCreditPack::SOURCE_PURCHASE ? 'purchase' : 'grant', $credits, 0, self::userActor($userId), [
                'bucket' => 'pack',
                'pack_id' => $pack->id,
                'expires_at' => $pack->expires_at->toIso8601String(),
                'reason' => $reason,
            ]);

            return $pack;
        });
    }

    /**
     * Manual correction that takes credits away (package first, then packs, then free).
     * Clamps at zero; returns what was actually removed.
     */
    public function deduct(Site $site, int $credits, ?int $userId, string $reason): int
    {
        if ($credits < 1) {
            throw new ScraperException('invalid_credits', 'Credits must be positive.');
        }

        $walletId = $this->wallet($site)->id;

        return DB::transaction(function () use ($walletId, $credits, $userId, $reason): int {
            $wallet = $this->lockWallet($walletId);
            $this->renewLocked($wallet);

            $left = $credits;
            $fromPackage = min($left, $wallet->package_credits_left);
            $wallet->package_credits_left -= $fromPackage;
            $left -= $fromPackage;

            $packs = [];
            foreach ($wallet->activePacksQuery()->lockForUpdate()->get() as $pack) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $pack->credits_left);
                $pack->credits_left -= $take;
                $pack->save();
                $packs[$pack->id] = $take;
                $left -= $take;
            }

            $fromFree = min($left, $wallet->free_credits_left);
            $wallet->free_credits_left -= $fromFree;
            $left -= $fromFree;
            $wallet->save();

            $removed = $credits - $left;
            $this->entry($wallet, 'adjust', -$removed, 0, self::userActor($userId), [
                'requested' => $credits,
                'package' => $fromPackage,
                'packs' => $packs,
                'free' => $fromFree,
                'reason' => $reason,
            ]);

            return $removed;
        });
    }

    /** Scheduled sweep: renews every wallet whose period ended. Returns how many renewed. */
    public function renewDue(): int
    {
        $count = 0;
        ScraperWallet::query()
            ->where('period_end', '<=', now())
            ->orderBy('id')
            ->pluck('id')
            ->each(function (string $id) use (&$count): void {
                DB::transaction(function () use ($id, &$count): void {
                    $wallet = $this->lockWallet($id);
                    if ($this->renewLocked($wallet)) {
                        $count++;
                    }
                });
            });

        return $count;
    }

    /** Scheduled sweep: zeroes expired packs with a ledger `expire` row each. */
    public function expirePacks(): int
    {
        $count = 0;
        ScraperCreditPack::query()
            ->where('credits_left', '>', 0)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get(['id', 'scraper_wallet_id'])
            ->each(function (ScraperCreditPack $row) use (&$count): void {
                DB::transaction(function () use ($row, &$count): void {
                    $wallet = $this->lockWallet($row->scraper_wallet_id);
                    $pack = ScraperCreditPack::query()->whereKey($row->id)->lockForUpdate()->first();
                    if (! $pack instanceof ScraperCreditPack || $pack->credits_left <= 0 || $pack->expires_at->isFuture()) {
                        return;
                    }

                    $this->entry($wallet, 'expire', -$pack->credits_left, 0, self::ACTOR_SYSTEM, [
                        'bucket' => 'pack',
                        'pack_id' => $pack->id,
                    ]);
                    $pack->credits_left = 0;
                    $pack->save();
                    $count++;
                });
            });

        return $count;
    }

    /** Scheduled sweep: refunds reservations the worker left open longer than the TTL. */
    public function releaseStale(): int
    {
        $hours = max(1, (int) config('scraper.reservation_ttl_hours', 24));
        $count = 0;

        ScraperReservation::query()
            ->where('status', ScraperReservation::STATUS_RESERVED)
            ->where('created_at', '<=', now()->subHours($hours))
            ->orderBy('created_at')
            ->pluck('id')
            ->each(function (string $id) use (&$count): void {
                $this->release($id, self::ACTOR_SYSTEM, stale: true);
                $count++;
            });

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function balanceOf(ScraperWallet $wallet): array
    {
        $packCredits = $wallet->packCreditsLeft();

        return [
            'package' => $wallet->package,
            'period_end' => $wallet->period_end?->toIso8601String(),
            'credits_left' => $wallet->free_credits_left + $wallet->package_credits_left + $packCredits,
            'free' => [
                'credits_left' => $wallet->free_credits_left,
                'places_left' => $wallet->free_places_left,
            ],
            'package_credits_left' => $wallet->package_credits_left,
            'pack_credits_left' => $packCredits,
        ];
    }

    private function lockWallet(string $id): ScraperWallet
    {
        return ScraperWallet::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function lockReservation(string $id): ScraperReservation
    {
        $reservation = ScraperReservation::query()->whereKey($id)->lockForUpdate()->first();
        if (! $reservation instanceof ScraperReservation) {
            throw new ScraperException('unknown_reservation', 'Unknown reservation.', 404);
        }

        return $reservation;
    }

    /**
     * Starts the next period(s) when period_end has passed: leftovers expire, free
     * and package buckets refill. Caller holds the wallet lock.
     */
    private function renewLocked(ScraperWallet $wallet): bool
    {
        $now = CarbonImmutable::now();
        if ($wallet->period_end === null || $wallet->period_end->greaterThan($now)) {
            return false;
        }

        $expired = [
            'free_credits' => $wallet->free_credits_left,
            'free_places' => $wallet->free_places_left,
            'package' => $wallet->package_credits_left,
        ];
        if ($expired['free_credits'] + $expired['free_places'] + $expired['package'] > 0) {
            $this->entry($wallet, 'expire', -($expired['free_credits'] + $expired['package']), -$expired['free_places'], self::ACTOR_SYSTEM, [
                'reason' => 'period_end',
                'buckets' => $expired,
                'period_start' => $wallet->period_start?->toIso8601String(),
            ]);
        }

        $start = CarbonImmutable::instance($wallet->period_end);
        $end = $start->addMonthNoOverflow();
        while ($end->lessThanOrEqualTo($now)) {
            $start = $end;
            $end = $start->addMonthNoOverflow();
        }

        $packageCredits = ScraperPackages::credits($wallet->package);
        $wallet->forceFill([
            'period_start' => $start,
            'period_end' => $end,
            'free_period_start' => $start,
            'free_credits_left' => ScraperPackages::freeCredits(),
            'free_places_left' => ScraperPackages::freePlaces(),
            'package_credits_left' => $packageCredits,
        ])->save();

        $this->entry($wallet, 'grant', ScraperPackages::freeCredits() + $packageCredits, ScraperPackages::freePlaces(), self::ACTOR_SYSTEM, [
            'reason' => 'period_start',
            'package' => $wallet->package,
            'buckets' => ['free_credits' => ScraperPackages::freeCredits(), 'package' => $packageCredits],
            'period_end' => $end->toIso8601String(),
        ]);

        return true;
    }

    /**
     * @return array{free_credits: int, free_places: int, package: int, packs: list<array{id: string, credits: int}>, short: int}
     */
    private function allocate(ScraperWallet $wallet, int $credits, int $places): array
    {
        // Free bucket: monthly credits, capped by the monthly place cap in proportion
        // (50 places with contact = 100 credits).
        $freePlaces = $places > 0 ? min($places, $wallet->free_places_left) : 0;
        $freeCap = $places > 0 ? intdiv($credits * $freePlaces, $places) : $credits;
        $freeCredits = min($wallet->free_credits_left, $freeCap);
        if ($places > 0 && $credits > 0) {
            $freePlaces = min($freePlaces, (int) ceil($freeCredits * $places / $credits));
        }

        $left = $credits - $freeCredits;
        $package = min($left, $wallet->package_credits_left);
        $left -= $package;

        $packs = [];
        if ($left > 0) {
            foreach ($wallet->activePacksQuery()->lockForUpdate()->get() as $pack) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $pack->credits_left);
                $packs[] = ['id' => (string) $pack->id, 'credits' => $take];
                $left -= $take;
            }
        }

        return [
            'free_credits' => $freeCredits,
            'free_places' => $freePlaces,
            'package' => $package,
            'packs' => $packs,
            'short' => $left,
        ];
    }

    /**
     * @param  array{free_credits: int, free_places: int, package: int, packs: list<array{id: string, credits: int}>, short: int}  $allocation
     */
    private function take(ScraperWallet $wallet, array $allocation): void
    {
        $wallet->free_credits_left -= $allocation['free_credits'];
        $wallet->free_places_left -= $allocation['free_places'];
        $wallet->package_credits_left -= $allocation['package'];
        $wallet->save();

        foreach ($allocation['packs'] as $row) {
            ScraperCreditPack::query()->whereKey($row['id'])->decrement('credits_left', $row['credits']);
        }
    }

    /**
     * @param  array<string, mixed>  $allocation
     * @return array{free_credits: int, free_places: int, package: int, packs: list<array{id: string, credits: int}>}
     */
    private function allocationRecord(array $allocation): array
    {
        return [
            'free_credits' => (int) $allocation['free_credits'],
            'free_places' => (int) $allocation['free_places'],
            'package' => (int) $allocation['package'],
            'packs' => array_values((array) $allocation['packs']),
        ];
    }

    /**
     * What goes back after charging $usedCredits in consumption order
     * (free → package → packs) inside the reservation's own allocation.
     *
     * @return array{free_credits: int, free_places: int, package: int, packs: list<array{id: string, credits: int}>}
     */
    private function refundFor(ScraperReservation $reservation, int $usedCredits, int $usedPlaces): array
    {
        $allocation = (array) $reservation->allocation;
        $left = $usedCredits;

        $freeCredits = (int) ($allocation['free_credits'] ?? 0);
        $useFree = min($left, $freeCredits);
        $left -= $useFree;

        $package = (int) ($allocation['package'] ?? 0);
        $usePackage = min($left, $package);
        $left -= $usePackage;

        $packs = [];
        foreach ((array) ($allocation['packs'] ?? []) as $row) {
            $held = (int) $row['credits'];
            $use = min($left, $held);
            $left -= $use;
            if ($held - $use > 0) {
                $packs[] = ['id' => (string) $row['id'], 'credits' => $held - $use];
            }
        }

        $freePlaces = (int) ($allocation['free_places'] ?? 0);

        return [
            'free_credits' => $freeCredits - $useFree,
            'free_places' => $freePlaces - min($usedPlaces, $freePlaces),
            'package' => $package - $usePackage,
            'packs' => $packs,
        ];
    }

    /**
     * Puts refunds back. Free buckets only while the reservation's free period is still
     * the wallet's free period (only a monthly renewal moves it); the package bucket
     * only while the package period is unchanged (renewal or package change refilled
     * it); packs only while unexpired. Anything not put back is reported as forfeited.
     *
     * @param  array{free_credits: int, free_places: int, package: int, packs: list<array{id: string, credits: int}>}  $refund
     * @return array{0: int, 1: int, 2: int} credited credits, credited free places, forfeited credits
     */
    private function giveBack(ScraperWallet $wallet, ScraperReservation $reservation, array $refund): array
    {
        $samePackagePeriod = $this->samePeriod($reservation->period_start, $wallet->period_start);
        $sameFreePeriod = $this->samePeriod(
            $reservation->free_period_start ?? $reservation->period_start,
            $wallet->free_period_start ?? $wallet->period_start,
        );

        $credited = 0;
        $places = 0;
        $forfeited = 0;

        if ($sameFreePeriod) {
            $wallet->free_credits_left += $refund['free_credits'];
            $wallet->free_places_left += $refund['free_places'];
            $credited += $refund['free_credits'];
            $places = $refund['free_places'];
        } else {
            $forfeited += $refund['free_credits'];
        }

        if ($samePackagePeriod) {
            $wallet->package_credits_left += $refund['package'];
            $credited += $refund['package'];
        } else {
            $forfeited += $refund['package'];
        }

        if ($sameFreePeriod || $samePackagePeriod) {
            $wallet->save();
        }

        foreach ($refund['packs'] as $row) {
            $updated = ScraperCreditPack::query()
                ->whereKey($row['id'])
                ->where('scraper_wallet_id', $wallet->id)
                ->where('expires_at', '>', now())
                ->increment('credits_left', $row['credits']);
            if ($updated > 0) {
                $credited += $row['credits'];
            } else {
                $forfeited += $row['credits'];
            }
        }

        return [$credited, $places, $forfeited];
    }

    private function samePeriod(?\DateTimeInterface $a, ?\DateTimeInterface $b): bool
    {
        return $a !== null && $b !== null && $a->getTimestamp() === $b->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function entry(ScraperWallet $wallet, string $type, int $credits, int $places, string $actor, array $meta = [], ?string $runRef = null, ?string $reservationId = null): ScraperLedgerEntry
    {
        return ScraperLedgerEntry::query()->create([
            'scraper_wallet_id' => $wallet->id,
            'type' => $type,
            'credits' => $credits,
            'places' => $places,
            'run_ref' => $runRef,
            'reservation_id' => $reservationId,
            'meta' => $meta === [] ? null : $meta,
            'actor' => mb_substr($actor, 0, 32),
        ]);
    }
}
