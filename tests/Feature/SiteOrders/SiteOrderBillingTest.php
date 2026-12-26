<?php

namespace Tests\Feature\SiteOrders;

use App\Enums\SiteStatus;
use App\Jobs\AdvanceSiteOrdersJob;
use App\Jobs\RunSiteOrderBillingJob;
use App\Jobs\SyncSiteOrderAccessJob;
use App\Mail\SiteOrderMail;
use App\Models\OpsNotification;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Services\SiteOrders\SiteOrderAccess;
use App\Services\SiteOrders\SiteOrderMailer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/** The first period of every order here ends 2027-02-10 10:00. */
class SiteOrderBillingTest extends SiteOrderTestCase
{
    private int $coolifyStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://coolify.example/api/v1/applications/app-1')
            ? Http::response(['message' => 'ok'], $this->coolifyStatus)
            : Http::response(['error' => 'unexpected'], 500));
    }

    public function test_reminders_go_out_seven_days_and_one_day_before_the_end_once(): void
    {
        $order = $this->delivered();

        $this->billing('2027-02-03 09:10');
        Mail::assertNothingSent();
        $this->billing('2027-02-04 09:10');
        $this->billing('2027-02-05 09:10');
        $this->assertTitles(['Döneminiz yakında bitiyor']);
        $this->billing('2027-02-09 10:00');
        $this->billing('2027-02-10 09:10');
        $this->assertTitles(['Döneminiz yakında bitiyor', 'Döneminiz bitmek üzere']);
        $this->assertSame(SiteOrder::ACTIVE, $order->refresh()->status);
    }

    public function test_grace_starts_at_the_end_and_lasts_seven_days(): void
    {
        $order = $this->delivered();

        $this->billing('2027-02-10 09:59:59');
        $this->assertSame(SiteOrder::ACTIVE, $order->refresh()->status);
        $this->billing('2027-02-10 10:00:00');
        $this->assertSame(SiteOrder::GRACE, $order->refresh()->status);
        $this->assertSame('2027-02-17 10:00:00', $order->grace_ends_at->toDateTimeString());

        $this->billing('2027-02-17 09:59:59');
        $this->assertSame([SiteOrder::GRACE, SiteStatus::Active], [$order->refresh()->status, $order->site->status]);
        $this->billing('2027-02-17 10:00:00');
        $this->assertSame([SiteOrder::SUSPENDED, true], [$order->refresh()->status, $order->stopped_site]);
        $this->assertSame(SiteStatus::Stopped, Site::query()->sole()->status);
        $this->assertTitles(['Döneminiz bitmek üzere', 'Döneminiz bitti', 'Siteniz geçici olarak kapatıldı']);
    }

    public function test_a_late_first_look_still_gives_seven_days(): void
    {
        $order = $this->delivered();
        $this->billing('2027-03-01 09:10:00');
        $this->assertSame([SiteOrder::GRACE, '2027-03-08 09:10:00'], [$order->refresh()->status, $order->grace_ends_at->toDateTimeString()]);
    }

    public function test_data_is_only_marked_after_thirty_days_and_never_deleted(): void
    {
        $this->user();
        $order = $this->suspended();

        $this->billing('2027-03-19 09:59:59');
        $this->assertNull($order->refresh()->deletion_pending_at);
        $this->billing('2027-03-19 10:00:00');
        $this->assertNotNull($order->refresh()->deletion_pending_at);
        $this->assertSame(SiteOrder::SUSPENDED, $order->status);
        $sent = OpsNotification::query()->where('notification_key', 'site_order_attention')->count();
        $this->assertGreaterThan(0, $sent);

        $this->billing('2027-06-01 09:10:00');
        $this->assertSame($sent, OpsNotification::query()->where('notification_key', 'site_order_attention')->count());
        $this->assertSame(1, Site::query()->count());
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
    }

    public function test_a_payment_reopens_a_suspended_site_from_today(): void
    {
        $order = $this->suspended();
        $order->forceFill(['deletion_pending_at' => now()])->save();
        $this->travelTo('2027-03-20 12:00:00');

        $this->hook($this->renewal())->assertOk()->assertJson(['status' => 'active']);
        Queue::assertPushed(SyncSiteOrderAccessJob::class);
        app(SiteOrderAccess::class)->sync($order->id);

        $order->refresh();
        $this->assertSame([SiteOrder::ACTIVE, false, null, null], [$order->status, $order->stopped_site, $order->suspended_at, $order->deletion_pending_at]);
        $this->assertSame('2027-04-20 12:00:00', $order->period_end->toDateTimeString());
        $this->assertSame(SiteStatus::Active, Site::query()->sole()->status);
    }

    public function test_a_payment_in_grace_continues_the_old_period_and_stops_nothing(): void
    {
        $order = $this->delivered();
        $this->billing('2027-02-12 09:10');
        $this->hook($this->renewal())->assertOk();
        $this->billing('2027-02-18 09:10');

        $this->assertSame([SiteOrder::ACTIVE, '2027-03-10 10:00:00'], [$order->refresh()->status, $order->period_end->toDateTimeString()]);
        Http::assertNothingSent();
    }

    public function test_a_payment_never_opens_a_site_an_operator_closed(): void
    {
        $order = $this->delivered(SiteStatus::Stopped);
        $this->billing('2027-02-10 10:00');
        $this->billing('2027-02-17 10:00');
        $this->assertSame([SiteOrder::SUSPENDED, false], [$order->refresh()->status, $order->stopped_site]);

        $this->hook($this->renewal())->assertOk();
        app(SiteOrderAccess::class)->sync($order->id);
        $this->assertSame(SiteStatus::Stopped, Site::query()->sole()->status);
        Http::assertNothingSent();
    }

    public function test_a_site_opened_by_hand_is_not_stopped_again(): void
    {
        $order = $this->suspended();
        Site::query()->sole()->forceFill(['status' => SiteStatus::Active])->save();

        $this->billing('2027-02-20 09:10');
        $this->assertSame(0, SiteOrderAccess::pending()->count());
        $this->assertSame(SiteStatus::Active, $order->site()->sole()->status);
    }

    public function test_a_stop_that_fails_is_shown_and_tried_again(): void
    {
        $order = $this->delivered();
        $this->billing('2027-02-10 10:00');
        $this->coolifyStatus = 500;
        $this->billing('2027-02-17 10:00');

        $this->assertNotNull($order->refresh()->access_error);
        $this->assertFalse($order->stopped_site);
        $this->assertSame(0, SiteOrderAccess::pending()->count());

        $this->coolifyStatus = 200;
        $this->travel(SiteOrderAccess::RETRY_MINUTES)->minutes();
        Queue::fake();
        (new AdvanceSiteOrdersJob)->handle();
        Queue::assertPushed(SyncSiteOrderAccessJob::class, 1);
        app(SiteOrderAccess::class)->sync($order->id);
        $this->assertSame([null, true], [$order->refresh()->access_error, $order->stopped_site]);
    }

    public function test_switched_off_nothing_moves(): void
    {
        $order = $this->delivered();
        $this->settings(['enabled' => false]);
        $this->billing('2027-05-01 09:10');
        $order->forceFill(['status' => SiteOrder::SUSPENDED])->save();
        app(SiteOrderAccess::class)->sync($order->id);

        $this->assertNull($order->refresh()->grace_ends_at);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_a_mail_that_failed_is_tried_the_next_day(): void
    {
        $order = $this->delivered();
        PlatformMailSetting::query()->update(['host' => null]);
        $this->billing('2027-02-04 09:10');
        $this->assertNotNull($order->refresh()->mail_error);

        PlatformMailSetting::query()->update(['host' => 'smtp.example.test']);
        $this->billing('2027-02-05 09:10');
        $this->assertNull($order->refresh()->mail_error);
        Mail::assertSentCount(1);
    }

    public function test_an_order_without_its_site_is_closed_quietly(): void
    {
        $order = $this->delivered();
        $order->site->forceDelete();
        $this->billing('2027-02-10 10:00');
        $this->assertSame(SiteOrder::CLOSED, $order->refresh()->status);
        Mail::assertNothingSent();
    }

    public function test_sites_without_an_order_are_never_touched(): void
    {
        $site = Site::factory()->create(['status' => SiteStatus::Active, 'coolify_app_uuid' => 'app-9']);
        $this->billing('2028-01-01 09:10');
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_the_mails_render_with_the_price_and_the_dates(): void
    {
        $order = $this->delivered();
        $order->forceFill(['grace_ends_at' => '2027-02-17 10:00:00'])->save();
        $html = (new SiteOrderMail(SiteOrderMailer::content($order, 'grace'), 'plane@example.test', 'destek@example.test'))->render();

        $this->assertStringContainsString('418,80 TL', $html);
        $this->assertStringContainsString('10.02.2027', $html);
        $this->assertStringContainsString('17.02.2027', $html);
        $this->assertStringContainsString('destek@example.test', $html);
    }

    private function suspended(): SiteOrder
    {
        $order = $this->delivered();
        $this->billing('2027-02-10 10:00');
        $this->billing('2027-02-17 10:00');

        return $order->refresh();
    }

    private function billing(string $at): void
    {
        $this->travelTo($at);
        app()->call([new RunSiteOrderBillingJob, 'handle']);
    }

    /** @param  list<string>  $titles */
    private function assertTitles(array $titles): void
    {
        $this->assertSame($titles, Mail::sent(SiteOrderMail::class)->map(fn (SiteOrderMail $mail): string => $mail->data['title'])->all());
    }
}
