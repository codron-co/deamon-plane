<?php

namespace Tests\Feature\SiteOrders;

use App\Enums\OpsRole;
use App\Jobs\LaunchSiteJob;
use App\Models\AuditLog;
use App\Models\CoolifyConnection;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Support\Lists\ListFragment;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Queue;

class SiteOrderPanelTest extends SiteOrderTestCase
{
    public function test_only_a_super_admin_gets_in(): void
    {
        $order = $this->order();
        $calls = [
            ['get', route('ops.site-orders.index')], ['get', route('ops.site-orders.create')], ['get', route('ops.site-orders.settings')], ['get', route('ops.site-orders.show', $order)],
            ['post', route('ops.site-orders.store')], ['put', route('ops.site-orders.settings.update')], ['post', route('ops.site-orders.retry', $order)], ['post', route('ops.site-orders.payment', $order)],
        ];

        foreach ($calls as [$method, $url]) {
            $this->{$method}($url)->assertRedirect(route('login'));
        }
        foreach (OpsRole::cases() as $role) {
            $this->actingAs($this->user($role));
            foreach ($calls as [$method, $url]) {
                $status = $this->{$method}($url)->status();
                $role === OpsRole::SuperAdmin ? $this->assertNotSame(403, $status, $url) : $this->assertSame(403, $status, $role->value.' '.$url);
            }
            $nav = $this->get(route('ops.fleet'));
            $role === OpsRole::SuperAdmin ? $nav->assertSee(route('ops.site-orders.index'), false) : $nav->assertDontSee(route('ops.site-orders.index'), false);
        }
    }

    public function test_the_list_searches_and_filters_in_place(): void
    {
        $this->order();
        $this->hook($this->body(['order_no' => 'SH-1002', 'payment_no' => 'PAY-9', 'site' => ['name' => 'Demir Atölye', 'subdomain' => 'demir']]))->assertCreated();
        SiteOrder::query()->where('order_no', 'SH-1002')->update(['status' => SiteOrder::FAILED]);
        $this->actingAs($this->user());

        $this->get(route('ops.site-orders.index'))->assertOk()->assertSee('Ayşe Çiçekçilik')->assertSee('Demir Atölye')->assertSee('data-ops-list-filter', false)
            ->assertSee('aria-label="'.__('site_orders.filters.open').'"', false);
        $this->withHeader(ListFragment::HEADER, ListFragment::VALUE)->get(route('ops.site-orders.index', ['q' => 'demir']))
            ->assertSee('Demir Atölye')->assertDontSee('Ayşe Çiçekçilik')->assertDontSee('<html', false);
        $this->get(route('ops.site-orders.index', ['status' => 'failed']))->assertSee('Demir Atölye')->assertDontSee('Ayşe Çiçekçilik');
        $this->get(route('ops.site-orders.index', ['status' => 'deletion_pending']))->assertSee(__('site_orders.empty.filtered_title'));
    }

    public function test_the_detail_shows_the_error_and_retry_continues(): void
    {
        $order = $this->order();
        $order->status = SiteOrder::FAILED;
        $order->putStep('create_site', ['state' => 'failed', 'error' => 'Sunucu <b>yok</b>', 'attempts' => 1]);
        $this->actingAs($this->user())->get(route('ops.site-orders.show', $order))->assertOk()->assertSee('Sunucu <b>yok</b>')->assertSee(__('site_orders.actions.retry'));

        Queue::fake();
        $this->post(route('ops.site-orders.retry', $order))->assertSessionHas('status');
        $this->assertSame([SiteOrder::LAUNCHING, null], [$order->refresh()->status, $order->step('create_site')['error']]);
        Queue::assertPushed(LaunchSiteJob::class, 1);
        $this->post(route('ops.site-orders.retry', $order))->assertSessionHas('error');

        $order->forceFill(['status' => SiteOrder::FAILED])->save();
        $this->settings(['enabled' => false]);
        $this->post(route('ops.site-orders.retry', $order))->assertSessionHas('error');
        $this->assertSame(SiteOrder::FAILED, $order->refresh()->status);
    }

    public function test_a_site_is_opened_by_hand_without_a_payment(): void
    {
        Queue::fake();
        $form = ['customer_name' => 'Can Usta', 'customer_email' => 'Can@Example.test', 'site_name' => 'Can Usta', 'subdomain' => 'can-usta', 'site_package_id' => $this->basic->id, 'period' => 'yearly'];
        $this->actingAs($this->user())->post(route('ops.site-orders.store'), $form)->assertRedirect();

        $order = SiteOrder::query()->sole();
        $this->assertStringStartsWith('ELLE-', $order->order_no);
        $this->assertSame(['manual', 'can@example.test', '4188.00', 0], [$order->source, $order->customer_email, $order->total, $order->payments()->count()]);
        Queue::assertPushed(LaunchSiteJob::class, 1);

        $this->post(route('ops.site-orders.store'), $form)->assertSessionHasErrors('subdomain');
        $this->settings(['enabled' => false]);
        $this->post(route('ops.site-orders.store'), ['subdomain' => 'baska'] + $form)->assertSessionHas('error');
        $this->assertSame(1, SiteOrder::query()->count());
    }

    public function test_a_payment_entered_by_hand_extends_once(): void
    {
        $order = $this->delivered();
        $this->actingAs($this->user());
        $this->post(route('ops.site-orders.payment', $order), ['payment_no' => 'EFT-77', 'period' => 'yearly'])->assertSessionHas('status');
        $this->post(route('ops.site-orders.payment', $order), ['payment_no' => 'EFT-77', 'period' => 'yearly'])->assertSessionHas('error');

        $this->assertSame('2028-02-10', $order->refresh()->period_end->toDateString());
        $this->get(route('ops.site-orders.show', $order))->assertSee('EFT-77');
    }

    public function test_settings_start_closed_and_keep_the_secret_to_themselves(): void
    {
        SiteOrderSetting::query()->delete();
        $this->assertFalse(SiteOrderSetting::isOn());
        $form = ['enabled' => '1', 'base_domain' => 'sitehemen.com', 'vat_rate' => '20'];
        $this->actingAs($this->user())->put(route('ops.site-orders.settings.update'), $form)->assertSessionHasErrors('enabled');
        $this->assertFalse(SiteOrderSetting::isOn());

        $this->put(route('ops.site-orders.settings.update'), ['webhook_secret' => 'kisa'] + $form)->assertSessionHasErrors('webhook_secret');
        $this->put(route('ops.site-orders.settings.update'), ['enabled' => '0', 'webhook_secret' => self::SECRET, 'starter_theme_id' => 'baslangic', 'package_ids' => [$this->basic->id]] + $form)->assertSessionHas('status');
        $this->get(route('ops.site-orders.settings'))->assertOk()->assertDontSee(self::SECRET);
        $this->assertStringNotContainsString(self::SECRET, (string) AuditLog::query()->get()->toJson());

        // Blank keeps the stored one.
        $this->put(route('ops.site-orders.settings.update'), ['enabled' => '0'] + $form)->assertSessionHas('status');
        $this->assertSame(self::SECRET, SiteOrderSetting::current()->webhook_secret);
    }

    public function test_sales_open_when_nothing_is_missing(): void
    {
        $this->settings(['enabled' => false]);
        $form = ['enabled' => '1', 'base_domain' => 'sitehemen.com', 'vat_rate' => '20', 'starter_theme_id' => 'baslangic', 'package_ids' => [$this->basic->id]];
        $this->actingAs($this->user())->put(route('ops.site-orders.settings.update'), $form)->assertSessionHasErrors('enabled');

        CoolifyConnection::factory()->create();
        $this->put(route('ops.site-orders.settings.update'), $form)->assertSessionHas('status');
        $this->assertTrue(SiteOrderSetting::isOn());
    }

    public function test_both_languages_have_the_same_texts(): void
    {
        $keys = static fn (string $locale): array => array_keys(Arr::dot((array) trans('site_orders', [], $locale)));
        $this->assertSame($keys('tr'), $keys('en'));
    }
}
