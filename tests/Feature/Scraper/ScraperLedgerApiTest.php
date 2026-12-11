<?php

namespace Tests\Feature\Scraper;

use App\Enums\SiteStatus;
use App\Models\ScraperCreditPack;
use App\Models\ScraperLedgerEntry;
use App\Models\ScraperReservation;
use App\Models\ScraperWallet;
use App\Models\Site;
use App\Services\Scraper\ScraperLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ScraperLedgerApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-scraper-service-token-value';

    protected function setUp(): void
    {
        parent::setUp();

        config(['scraper.service_token' => self::TOKEN]);
    }

    public function test_api_is_absent_without_a_configured_token(): void
    {
        config(['scraper.service_token' => '']);
        $this->site();

        $this->getJson('/api/scraper/balance?site=shop', ['Authorization' => 'Bearer anything'])->assertNotFound();
    }

    public function test_wrong_or_missing_token_is_refused(): void
    {
        $this->site();

        $this->getJson('/api/scraper/balance?site=shop')->assertUnauthorized();
        $this->getJson('/api/scraper/balance?site=shop', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->postJson('/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'r1', 'credits' => 10, 'places' => 10], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->assertSame(0, ScraperReservation::query()->count());
    }

    public function test_balance_opens_the_wallet_with_the_free_allowance(): void
    {
        $this->site();

        $this->api('GET', '/api/scraper/balance?site=shop')
            ->assertOk()
            ->assertJsonPath('package', 'free')
            ->assertJsonPath('credits_left', 100)
            ->assertJsonPath('free.credits_left', 100)
            ->assertJsonPath('free.places_left', 50)
            ->assertJsonStructure(['package', 'period_end', 'credits_left', 'free' => ['credits_left', 'places_left']]);

        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'grant')->count());
    }

    public function test_unknown_site_and_bad_input(): void
    {
        $this->api('GET', '/api/scraper/balance?site=nope')->assertNotFound()->assertJsonPath('error', 'unknown_site');
        $this->site();
        $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'credits' => 0, 'places' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');
    }

    public function test_free_site_with_contact_gets_fifty_businesses_for_a_hundred_credits(): void
    {
        $this->site();

        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 100, 'places' => 50])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json('reservation_id');

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(0, $wallet->free_credits_left);
        $this->assertSame(0, $wallet->free_places_left);
        $this->assertSame('reserved', ScraperReservation::query()->findOrFail($id)->status);
    }

    public function test_free_place_cap_blocks_a_bigger_run_and_changes_nothing(): void
    {
        $this->site();

        $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 100, 'places' => 100])
            ->assertStatus(402)
            ->assertJsonPath('error', 'insufficient_credits')
            ->assertJsonPath('balance.credits_left', 100);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(100, $wallet->free_credits_left);
        $this->assertSame(50, $wallet->free_places_left);
        $this->assertSame(0, ScraperReservation::query()->count());
    }

    public function test_consumption_order_is_free_then_package_then_soonest_pack(): void
    {
        $site = $this->site();
        $ledger = app(ScraperLedger::class);
        $ledger->setPackage($site, 'starter', 'user:1');
        $late = $ledger->grantPack($site, 5000, 90, ScraperCreditPack::SOURCE_PURCHASE, null, 'invoice 2');
        $soon = $ledger->grantPack($site, 5000, 30, ScraperCreditPack::SOURCE_PURCHASE, null, 'invoice 1');

        // 12.000 places, 1 credit each: free 50 → package 10.000 → soon pack 1.950.
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 12000, 'places' => 12000])
            ->assertOk()
            ->json('reservation_id');

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(50, $wallet->free_credits_left);
        $this->assertSame(0, $wallet->free_places_left);
        $this->assertSame(0, $wallet->package_credits_left);
        $this->assertSame(5000 - 1950, $soon->fresh()->credits_left);
        $this->assertSame(5000, $late->fresh()->credits_left);

        $allocation = ScraperReservation::query()->findOrFail($id)->allocation;
        $this->assertSame(50, $allocation['free_credits']);
        $this->assertSame(10000, $allocation['package']);
        $this->assertSame([['id' => $soon->id, 'credits' => 1950]], $allocation['packs']);
    }

    public function test_settle_refunds_last_consumed_first_and_is_idempotent(): void
    {
        $site = $this->site();
        app(ScraperLedger::class)->setPackage($site, 'starter', 'user:1');

        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 1000, 'places' => 500])->json('reservation_id');
        // Reserved: free 100 credits / 50 places, package 900.
        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 300, 'places' => 150])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('refunded', 700);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(0, $wallet->free_credits_left);
        $this->assertSame(0, $wallet->free_places_left);
        $this->assertSame(10000 - 200, $wallet->package_credits_left);

        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 0, 'places' => 0])
            ->assertOk()
            ->assertJsonPath('refunded', 700);
        $this->assertSame(10000 - 200, ScraperWallet::query()->firstOrFail()->package_credits_left);
        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'settle')->count());
    }

    public function test_settle_above_the_reservation_is_capped(): void
    {
        $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 40, 'places' => 40])->json('reservation_id');

        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 90, 'places' => 90])
            ->assertOk()
            ->assertJsonPath('refunded', 0);

        $this->assertSame(60, ScraperWallet::query()->firstOrFail()->free_credits_left);
        $entry = ScraperLedgerEntry::query()->where('type', 'settle')->firstOrFail();
        $this->assertSame(90, $entry->meta['over_reported']['credits']);
    }

    public function test_release_returns_everything_and_closed_reservations_stay_closed(): void
    {
        $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 60, 'places' => 30])->json('reservation_id');

        $this->api('POST', '/api/scraper/release', ['reservation_id' => $id])->assertOk()->assertJsonPath('ok', true);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(100, $wallet->free_credits_left);
        $this->assertSame(50, $wallet->free_places_left);

        $this->api('POST', '/api/scraper/release', ['reservation_id' => $id])->assertOk()->assertJsonPath('refunded', 0);
        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 10, 'places' => 10])
            ->assertStatus(409)
            ->assertJsonPath('error', 'reservation_closed');
        $this->api('POST', '/api/scraper/release', ['reservation_id' => '01JUNKNOWNRESERVATION00000'])->assertNotFound();
    }

    public function test_same_open_run_ref_returns_the_same_reservation(): void
    {
        $this->site();
        $first = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 20, 'places' => 20])->json('reservation_id');
        $second = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 20, 'places' => 20])->json('reservation_id');

        $this->assertSame($first, $second);
        $this->assertSame(80, ScraperWallet::query()->firstOrFail()->free_credits_left);

        $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 30, 'places' => 30])
            ->assertStatus(409)
            ->assertJsonPath('error', 'run_already_reserved');
    }

    public function test_refund_after_a_period_renewal_does_not_refill_the_new_period(): void
    {
        $site = $this->site();
        app(ScraperLedger::class)->setPackage($site, 'starter', 'user:1');
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 1000, 'places' => 1000])->json('reservation_id');

        $this->travel(32)->days();

        $this->api('POST', '/api/scraper/release', ['reservation_id' => $id])->assertOk()->assertJsonPath('refunded', 0);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(10000, $wallet->package_credits_left);
        $this->assertSame(100, $wallet->free_credits_left);
        $this->assertSame(1000, ScraperLedgerEntry::query()->where('type', 'release')->firstOrFail()->meta['forfeited']);
    }

    public function test_package_change_keeps_the_free_refund_of_an_open_reservation(): void
    {
        $site = $this->site();
        $ledger = app(ScraperLedger::class);
        $ledger->setPackage($site, 'starter', 'user:1');
        // 100 free credits / 50 free businesses + 900 package credits.
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 1000, 'places' => 500])->json('reservation_id');
        $freeStart = ScraperWallet::query()->firstOrFail()->free_period_start;

        $this->travel(2)->days();
        $ledger->setPackage($site, 'growth', 'user:1');

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame($freeStart->getTimestamp(), $wallet->free_period_start->getTimestamp());
        $this->assertSame(0, $wallet->free_credits_left);

        $this->api('POST', '/api/scraper/release', ['reservation_id' => $id])->assertOk()->assertJsonPath('refunded', 100);

        $wallet->refresh();
        $this->assertSame(100, $wallet->free_credits_left);
        $this->assertSame(50, $wallet->free_places_left);
        $this->assertSame(30000, $wallet->package_credits_left);
        $this->assertSame(900, ScraperLedgerEntry::query()->where('type', 'release')->firstOrFail()->meta['forfeited']);
    }

    public function test_monthly_renewal_moves_the_free_period(): void
    {
        $site = $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 40, 'places' => 20])->json('reservation_id');
        $before = ScraperWallet::query()->firstOrFail()->free_period_start;

        $this->travel(32)->days();
        $this->api('POST', '/api/scraper/release', ['reservation_id' => $id])->assertOk()->assertJsonPath('refunded', 0);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertTrue($wallet->free_period_start->greaterThan($before));
        $this->assertSame($wallet->period_start->getTimestamp(), $wallet->free_period_start->getTimestamp());
        $this->assertSame(100, $wallet->free_credits_left);
    }

    public function test_settle_after_the_stale_sweep_charges_again_and_is_idempotent(): void
    {
        $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 40, 'places' => 20])->json('reservation_id');

        $this->travel(25)->hours();
        $this->artisan('scraper:release-stale')->assertSuccessful();
        $this->assertSame(ScraperReservation::STATUS_EXPIRED, ScraperReservation::query()->findOrFail($id)->status);
        $this->assertSame(100, ScraperWallet::query()->firstOrFail()->free_credits_left);

        $first = $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 30, 'places' => 15])
            ->assertOk()
            ->assertJsonPath('status', 'late_settled')
            ->assertJsonPath('charged', 30)
            ->assertJsonPath('shortfall', 0)
            ->assertJsonPath('refunded', 0)
            ->json();

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(70, $wallet->free_credits_left);
        $this->assertSame(35, $wallet->free_places_left);

        $entry = ScraperLedgerEntry::query()->where('type', 'late_settle')->firstOrFail();
        $this->assertSame(-30, $entry->credits);
        $this->assertSame(-15, $entry->places);
        $this->assertSame($id, $entry->reservation_id);

        $this->assertSame($first, $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 40, 'places' => 20])->assertOk()->json());
        $this->assertSame(70, ScraperWallet::query()->firstOrFail()->free_credits_left);
        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'late_settle')->count());

        $reservation = ScraperReservation::query()->findOrFail($id);
        $this->assertSame(ScraperReservation::STATUS_LATE_SETTLED, $reservation->status);
        $this->assertSame(30, $reservation->used_credits);
    }

    public function test_late_settle_never_goes_negative_and_records_the_shortfall(): void
    {
        $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 100, 'places' => 50])->json('reservation_id');

        $this->travel(25)->hours();
        $this->artisan('scraper:release-stale')->assertSuccessful();
        $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-2', 'credits' => 80, 'places' => 40])->assertOk();

        // Over-reported: capped at the reservation (100), only 20 left to take.
        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 500, 'places' => 250])
            ->assertOk()
            ->assertJsonPath('status', 'late_settled')
            ->assertJsonPath('charged', 20)
            ->assertJsonPath('shortfall', 80);

        $wallet = ScraperWallet::query()->firstOrFail();
        $this->assertSame(0, $wallet->free_credits_left);
        $this->assertSame(0, $wallet->free_places_left);
        $this->assertSame(0, app(ScraperLedger::class)->balance(Site::query()->firstOrFail())['credits_left']);

        $entry = ScraperLedgerEntry::query()->where('type', 'late_settle')->firstOrFail();
        $this->assertSame(-20, $entry->credits);
        $this->assertSame(80, $entry->meta['shortfall']);
        $this->assertSame(['credits' => 500, 'places' => 250], $entry->meta['over_reported']);
        $this->assertSame(80, ScraperReservation::query()->findOrFail($id)->shortfall);

        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 100, 'places' => 50])
            ->assertOk()
            ->assertJsonPath('charged', 20)
            ->assertJsonPath('shortfall', 80);
        $this->assertSame(1, ScraperLedgerEntry::query()->where('type', 'late_settle')->count());
    }

    public function test_normal_settle_reports_status_and_charge(): void
    {
        $this->site();
        $id = $this->api('POST', '/api/scraper/reserve', ['site' => 'shop', 'run_ref' => 'run-1', 'credits' => 40, 'places' => 20])->json('reservation_id');

        $this->api('POST', '/api/scraper/settle', ['reservation_id' => $id, 'credits' => 30, 'places' => 15])
            ->assertOk()
            ->assertJsonPath('status', 'settled')
            ->assertJsonPath('refunded', 10)
            ->assertJsonPath('charged', 30)
            ->assertJsonPath('shortfall', 0);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function api(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->json($method, $uri, $body, ['Authorization' => 'Bearer '.self::TOKEN]);
    }

    private function site(): Site
    {
        return Site::factory()->create([
            'name' => 'Shop',
            'slug' => 'shop',
            'primary_domain' => 'shop.example.test',
            'status' => SiteStatus::Active,
        ]);
    }
}
