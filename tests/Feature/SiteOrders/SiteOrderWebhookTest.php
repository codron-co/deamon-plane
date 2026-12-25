<?php

namespace Tests\Feature\SiteOrders;

use App\Jobs\LaunchSiteJob;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayment;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class SiteOrderWebhookTest extends SiteOrderTestCase
{
    public function test_a_paid_order_is_recorded_with_the_price_of_the_package(): void
    {
        Queue::fake();

        $this->hook($this->body())->assertCreated()->assertJson([
            'ok' => true, 'duplicate' => false, 'order_no' => 'SH-1001', 'status' => 'launching', 'address' => 'https://ayse-cicek.sitehemen.com',
        ]);

        $order = SiteOrder::query()->sole();
        $this->assertSame(['349.00', 20, '418.80', 'TRY'], [$order->amount, $order->vat_rate, $order->total, $order->currency]);
        $this->assertSame('2027-02-10 10:00:00', $order->period_end->toDateTimeString());
        $this->assertNull($order->site_id);
        $this->assertSame('PAY-1', SiteOrderPayment::query()->sole()->payment_no);
        Queue::assertPushed(LaunchSiteJob::class, 1);
        $this->assertSame(0, Site::query()->count());
    }

    public function test_the_same_order_again_never_makes_a_second_one(): void
    {
        $this->order();

        $this->hook($this->body())->assertOk()->assertJson(['ok' => true, 'duplicate' => true]);
        // The same amount written as a number, and other wishes, are still the same order.
        $this->hook($this->body(['amount' => 418.8, 'meta' => ['theme' => 'x']]))->assertOk();

        $this->assertSame(1, SiteOrder::query()->count());
        $this->assertSame(1, SiteOrderPayment::query()->count());
        Queue::assertPushed(LaunchSiteJob::class, 1);
    }

    public function test_an_order_number_or_payment_with_other_data_is_a_conflict(): void
    {
        $this->order();

        $this->hook($this->body(['customer' => ['email' => 'baska@example.test']]))->assertStatus(409)->assertJson(['error' => 'order_conflict']);
        $this->hook($this->body(['order_no' => 'SH-1002']))->assertStatus(409)->assertJson(['error' => 'payment_conflict']);
        $this->assertSame(1, SiteOrder::query()->count());
    }

    public function test_a_wrong_signature_an_old_time_and_a_repeated_nonce_are_refused(): void
    {
        $this->hook($this->body(), secret: str_repeat('x', 40))->assertUnauthorized()->assertJson(['error' => 'unauthorized']);
        $this->hook($this->body(), time: now()->timestamp - 301)->assertUnauthorized();
        $this->hook($this->body(), time: now()->timestamp + 301)->assertUnauthorized();
        $this->hook($this->body(), nonce: 'short')->assertUnauthorized();
        $this->postJson('/webhooks/site-orders', $this->body())->assertUnauthorized();
        $this->assertSame(0, SiteOrder::query()->count());

        Queue::fake();
        $this->hook($this->body(), time: now()->timestamp - 300, nonce: 'nonce-used-once')->assertCreated();
        $this->hook($this->body(), nonce: 'nonce-used-once')->assertUnauthorized();
    }

    public function test_a_changed_body_breaks_the_signature(): void
    {
        $this->hook($this->body(), sent: $this->body(['amount' => '1.00']))->assertStatus(401)->assertJsonPath('error', 'unauthorized');
        $this->assertSame(0, SiteOrder::query()->count());
    }

    public function test_an_internal_package_is_sold_only_when_it_is_ticked(): void
    {
        $pro = SitePackage::query()->create([
            'name' => 'Site Oluşturucu Pro', 'slug' => 'site-olusturucu-pro', 'all_modules' => false, 'modules' => ['blog'],
            'price_monthly' => '699.00', 'price_yearly' => '6990.00', 'currency' => 'TRY', 'is_active' => true, 'is_internal' => true,
        ]);
        $body = $this->body(['package' => 'site-olusturucu-pro', 'period' => 'yearly', 'amount' => '8388.00']);

        $this->hook($body)->assertStatus(422)->assertJsonPath('error', 'package_unavailable');
        $this->settings(['package_ids' => [$this->basic->id, $pro->id]]);
        $this->hook($body)->assertCreated();
        $this->assertSame($pro->id, SiteOrder::query()->sole()->site_package_id);
    }

    public function test_the_address_does_not_exist_without_a_secret(): void
    {
        $this->settings(['webhook_secret' => null]);

        $this->hook($this->body())->assertNotFound();
        $this->hook($this->body(), secret: '')->assertNotFound();
    }

    public function test_a_large_body_is_refused_before_the_signature(): void
    {
        $this->hook($this->body(['site' => ['name' => str_repeat('a', 40_000)]]), secret: 'wrong')->assertStatus(413);
    }

    public function test_switched_off_nothing_is_recorded(): void
    {
        $this->settings(['enabled' => false]);
        Queue::fake();
        $audits = AuditLog::query()->count();

        $this->hook($this->body())->assertStatus(503)->assertJson(['error' => 'closed'])->assertHeader('Retry-After');

        $this->assertSame(0, SiteOrder::query()->count());
        $this->assertSame($audits, AuditLog::query()->count());
        Queue::assertNothingPushed();
    }

    #[DataProvider('refusals')]
    public function test_the_price_and_the_package_come_from_the_record(array $changes, string $error): void
    {
        $this->hook($this->body($changes))->assertStatus(422)->assertJson(['error' => $error]);

        $this->assertSame(0, SiteOrder::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'site_order.rejected']);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'too little' => [['amount' => '1.00'], 'amount_mismatch'],
            'one kuruş less' => [['amount' => '418.79'], 'amount_mismatch'],
            'net price' => [['amount' => '349.00'], 'amount_mismatch'],
            'monthly price for a year' => [['period' => 'yearly'], 'amount_mismatch'],
            'other currency' => [['currency' => 'USD'], 'amount_mismatch'],
            'package that is not sold' => [['package' => 'kurumsal'], 'package_unavailable'],
            'unknown package' => [['package' => 'yok'], 'package_unavailable'],
        ];
    }

    public function test_a_package_without_a_price_is_never_free(): void
    {
        $this->basic->update(['price_monthly' => null]);
        $this->hook($this->body(['amount' => '0']))->assertStatus(422)->assertJson(['error' => 'price_missing']);

        $this->basic->update(['price_monthly' => '0.00']);
        $this->hook($this->body(['amount' => '0']))->assertStatus(422)->assertJson(['error' => 'price_missing']);
    }

    public function test_bad_fields_are_named(): void
    {
        $this->hook($this->body(['order_no' => 'ELLE-12345', 'customer' => ['email' => 'x'], 'amount' => '4,18']))
            ->assertStatus(422)->assertJson(['error' => 'validation_failed'])
            ->assertJsonStructure(['errors' => ['order_no', 'customer.email', 'amount']]);
        $this->hook(['event' => 'order.deleted'])->assertStatus(422);
        $this->hook([])->assertStatus(422);
    }

    public function test_a_taken_or_reserved_name_gets_a_number(): void
    {
        Site::factory()->create(['slug' => 'ayse-cicek', 'primary_domain' => 'ayse.example.test']);
        $order = $this->order();
        $this->assertSame('ayse-cicek-2.sitehemen.com', $order->host);

        $this->hook($this->body(['order_no' => 'SH-1002', 'payment_no' => 'PAY-9']))->assertJson(['address' => 'https://ayse-cicek-3.sitehemen.com']);
        $this->hook($this->body(['order_no' => 'SH-1003', 'payment_no' => 'PAY-10', 'site' => ['subdomain' => 'admin']]))->assertJson(['address' => 'https://admin-2.sitehemen.com']);
        $this->hook($this->body(['order_no' => 'SH-1004', 'payment_no' => 'PAY-11', 'site' => ['subdomain' => '']]))->assertJson(['address' => 'https://ayse-cicekcilik.sitehemen.com']);
    }

    public function test_wishes_of_the_cart_are_stored_and_never_refuse_an_order(): void
    {
        $order = $this->order(['meta' => ['theme' => 'ozel-tema', 'modules' => ['blog', 'shop', 'blog', 7, 'kötü <b>']]]);
        $this->assertSame('ozel-tema', $order->requested_theme);
        $this->assertSame(['blog', 'shop'], $order->requested_modules);
        $this->assertSame('418.80', $order->total);

        $this->hook($this->body(['order_no' => 'SH-1002', 'payment_no' => 'PAY-9', 'meta' => 'bozuk']))->assertCreated();
        $this->assertNull(SiteOrder::query()->where('order_no', 'SH-1002')->sole()->requested_theme);
    }

    public function test_a_renewal_extends_from_the_end_of_the_period_once(): void
    {
        $order = $this->delivered();

        $this->hook($this->renewal())->assertOk()->assertJson(['ok' => true, 'duplicate' => false]);
        $this->hook($this->renewal())->assertOk()->assertJson(['duplicate' => true]);

        $order->refresh();
        $this->assertSame('2027-03-10 10:00:00', $order->period_end->toDateTimeString());
        $this->assertSame('2027-03-10', $order->site->agreement->ends_at->toDateString());
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_a_renewal_is_checked_like_an_order(): void
    {
        $this->hook($this->renewal())->assertNotFound()->assertJson(['error' => 'order_not_found']);
        $order = $this->delivered();

        $this->hook($this->renewal(['amount' => '10.00']))->assertStatus(422)->assertJson(['error' => 'amount_mismatch']);
        $this->hook($this->renewal(['payment_no' => 'PAY-1']))->assertStatus(409)->assertJson(['error' => 'payment_conflict']);
        $order->site->forceDelete();
        $this->hook($this->renewal())->assertStatus(409)->assertJson(['error' => 'order_closed']);
        $this->assertSame(1, $order->payments()->count());
    }

    public function test_the_secret_is_encrypted_and_hidden(): void
    {
        $this->assertStringNotContainsString(self::SECRET, (string) DB::table('site_order_settings')->value('webhook_secret'));
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode(SiteOrderSetting::current()));
    }
}
