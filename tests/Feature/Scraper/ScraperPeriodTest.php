<?php

namespace Tests\Feature\Scraper;

use App\Enums\SiteStatus;
use App\Models\ScraperCreditPack;
use App\Models\ScraperLedgerEntry;
use App\Models\ScraperReservation;
use App\Models\ScraperWallet;
use App\Models\Site;
use App\Services\Scraper\ScraperLedger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScraperPeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_renew_command_refills_monthly_buckets_without_roll_over(): void
    {
        $site = $this->site();
        $ledger = app(ScraperLedger::class);
        $ledger->setPackage($site, 'growth', 'user:1');
        $reservation = $ledger->reserve($site, 'run-1', 5000, 5000);
        $ledger->settle($reservation->id, 5000, 5000);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(30000 - 4950, $wallet->package_credits_left);
        $firstEnd = $wallet->period_end;

        $this->travel(31)->days();
        $this->artisan('scraper:renew-periods')->assertSuccessful();

        $wallet->refresh();
        $this->assertSame(30000, $wallet->package_credits_left);
        $this->assertSame(100, $wallet->free_credits_left);
        $this->assertSame(50, $wallet->free_places_left);
        $this->assertTrue($wallet->period_start->equalTo($firstEnd));
        $this->assertTrue($wallet->period_end->isFuture());

        $expire = ScraperLedgerEntry::query()->where('type', 'expire')->where('meta->reason', 'period_end')->firstOrFail();
        // Leftover package credits and the 50 unused free credits.
        $this->assertSame(-(30000 - 4950 + 50), $expire->credits);

        // A second run in the same period is a no-op.
        $this->artisan('scraper:renew-periods')->assertSuccessful();
        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'expire')->where('meta->reason', 'period_end')->count());
    }

    public function test_long_idle_wallet_jumps_to_the_current_period(): void
    {
        $site = $this->site();
        app(ScraperLedger::class)->wallet($site);

        $this->travel(100)->days();
        $this->artisan('scraper:renew-periods')->assertSuccessful();

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertTrue($wallet->period_start->isPast());
        $this->assertTrue($wallet->period_end->isFuture());
        $this->assertTrue($wallet->period_end->lessThanOrEqualTo(now()->addMonthNoOverflow()));
    }

    public function test_expired_packs_are_zeroed_with_an_expire_entry(): void
    {
        $site = $this->site();
        $pack = app(ScraperLedger::class)->grantPack($site, 5000, 90, ScraperCreditPack::SOURCE_PURCHASE, null, 'invoice');

        $this->travel(91)->days();
        $this->artisan('scraper:renew-periods')->assertSuccessful();

        $this->assertSame(0, $pack->fresh()->credits_left);
        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'expire')->where('meta->bucket', 'pack')->count());
        $this->assertSame(100, app(ScraperLedger::class)->balance($site)['credits_left']);
    }

    public function test_stale_reservations_are_refunded(): void
    {
        $site = $this->site();
        $ledger = app(ScraperLedger::class);
        $old = $ledger->reserve($site, 'run-old', 30, 30);

        $this->travel(25)->hours();
        $fresh = $ledger->reserve($site, 'run-new', 10, 10);

        $this->artisan('scraper:release-stale')->assertSuccessful();

        $this->assertSame(ScraperReservation::STATUS_EXPIRED, $old->fresh()->status);
        $this->assertSame(ScraperReservation::STATUS_RESERVED, $fresh->fresh()->status);
        $this->assertSame(90, ScraperWallet::query()->firstOrFail()->free_credits_left);
        $this->assertSame('system', ScraperLedgerEntry::query()->where('type', 'release')->firstOrFail()->actor);
    }

    public function test_commands_are_scheduled_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'scraper:'));

        $this->assertCount(2, $events);
        $events->each(fn ($event) => $this->assertTrue($event->withoutOverlapping));
    }

    private function site(): Site
    {
        return Site::factory()->create(['slug' => 'shop', 'status' => SiteStatus::Active]);
    }
}
