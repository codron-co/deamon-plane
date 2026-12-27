<?php

namespace Tests\Feature\SiteOrders;

use App\Enums\Channel;
use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Jobs\AdvanceSiteOrdersJob;
use App\Jobs\LaunchSiteJob;
use App\Mail\SiteOrderMail;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Services\Agent\AdminAgentResult;
use App\Services\Agent\AgentHealthResult;
use App\Services\Agent\SiteAgentClient;
use App\Services\Cloudflare\SharedDnsZones;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\SiteOrders\SiteLauncher;
use App\Services\Sites\SiteProvisioner;
use App\Services\Sites\SiteProvisionException;
use App\Services\Themes\ThemeRolloutException;
use App\Services\Themes\ThemeRolloutService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use RuntimeException;

class SiteLaunchTest extends SiteOrderTestCase
{
    /** What the outside world does; tests change it between two runs. */
    private string $build = 'active';

    private string $install = 'active';

    private bool $answers = true;

    private ?AdminAgentResult $adminAnswer = null;

    /** @var list<array<string, mixed>> */
    private array $admins = [];

    /** @var array<string, int> */
    private array $calls = ['start' => 0, 'assign' => 0, 'create' => 0, 'resend' => 0];

    private ?string $assigned = null;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->mock(SiteProvisioner::class, function (MockInterface $mock): void {
            $mock->shouldReceive('start')->andReturnUsing(function (Site $site): void {
                $this->calls['start']++;
                match ($this->build) {
                    'refused' => throw new SiteProvisionException('Coolify bağlantısı yok.'),
                    'crash' => throw new RuntimeException('worker killed'),
                    default => $site->forceFill(['status' => SiteStatus::from($this->build), 'coolify_app_uuid' => 'app-'.$site->id])->save(),
                };
            });
        });
        $this->mock(ThemeRolloutService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('assign')->andReturnUsing(function (Site $site, Theme $theme): SiteThemeInstallation {
                $this->calls['assign']++;
                $this->assigned = $theme->theme_id;
                if ($this->install === 'refused') {
                    throw new ThemeRolloutException('CMS sürümü eski.');
                }

                return SiteThemeInstallation::query()->updateOrCreate(['site_id' => $site->id, 'theme_id' => $theme->id], [
                    'ref' => 'main', 'status' => ThemeInstallationStatus::from($this->install), 'is_active' => $this->install === 'active',
                    'last_error' => $this->install === 'error' ? 'Klon alınamadı.' : null,
                ]);
            });
        });
        $this->mock(SiteAgentClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('health')->andReturnUsing(fn (): AgentHealthResult => new AgentHealthResult('x', $this->answers, null, null, null, null, null, null, null, '', []));
            $mock->shouldReceive('listAdmins')->andReturnUsing(fn (): AdminAgentResult => AdminAgentResult::success(admins: $this->admins));
            $mock->shouldReceive('createAdmin')->andReturnUsing(function (Site $site, array $payload): AdminAgentResult {
                $this->calls['create']++;
                $this->assertSame('invite', $payload['password_mode']);
                $this->assertArrayNotHasKey('password', $payload);
                $this->admins[] = ['id' => 5, 'email' => $payload['email'], 'password_is_set' => false];

                return $this->adminAnswer ?? AdminAgentResult::success();
            });
            $mock->shouldReceive('sendAdminPasswordInvite')->andReturnUsing(function (): AdminAgentResult {
                $this->calls['resend']++;

                return $this->adminAnswer ?? AdminAgentResult::success();
            });
        });
    }

    public function test_an_order_becomes_a_site_with_everything_in_place(): void
    {
        $order = $this->launch($this->order());

        $this->assertSame(SiteOrder::ACTIVE, $order->status);
        $site = $order->site;
        $this->assertSame(['ayse-cicek', 'ayse-cicek.sitehemen.com', Channel::Beta], [$site->slug, $site->primary_domain, $site->channel]);
        $this->assertSame(SiteAgreement::MODE_ENFORCE, $site->agreement->mode);
        $this->assertSame($this->basic->id, $site->agreement->site_package_id);
        $this->assertSame('2027-02-10', $site->agreement->ends_at->toDateString());
        $this->assertSame('baslangic', $order->applied_theme);
        Mail::assertSent(SiteOrderMail::class, fn (SiteOrderMail $mail): bool => $mail->hasTo('ayse@example.test') && $mail->data['title'] === 'Siteniz hazır');

        // Again and again: nothing more happens.
        $this->launch($order);
        $order->forceFill(['status' => SiteOrder::LAUNCHING])->save();
        $this->launch($order);
        $this->assertSame(['start' => 1, 'assign' => 1, 'create' => 1, 'resend' => 0], $this->calls);
        $this->assertSame(1, Site::query()->count());
        Mail::assertSentCount(1);
    }

    public function test_the_job_and_the_minute_job_build_the_order(): void
    {
        $order = $this->order();
        (new AdvanceSiteOrdersJob)->handle();
        Queue::assertPushed(LaunchSiteJob::class, 1); // still waiting in the queue: no second one
        $this->travel(181)->seconds(); // lost with its worker
        (new AdvanceSiteOrdersJob)->handle();
        Queue::assertPushed(LaunchSiteJob::class, 2);

        app()->call([new LaunchSiteJob($order->id), 'handle']);
        $this->assertSame(SiteOrder::ACTIVE, $order->refresh()->status);
    }

    public function test_switched_off_the_chain_stands_still(): void
    {
        $order = $this->order();
        $this->settings(['enabled' => false]);
        Queue::fake();

        (new AdvanceSiteOrdersJob)->handle();
        $this->launch($order);

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        $this->assertSame(0, Site::query()->count());
        $this->assertSame(SiteOrder::LAUNCHING, $order->refresh()->status);
    }

    public function test_a_failed_site_record_leaves_nothing_and_the_retry_makes_one(): void
    {
        $order = $this->order();
        $order->forceFill(['site_package_id' => null])->save();

        $this->assertFailed($this->launch($order), 'create_site', 'silinmiş');
        $this->assertSame(0, Site::query()->count());

        $order->forceFill(['site_package_id' => $this->basic->id])->save();
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
        $this->assertSame(1, Site::query()->count());
    }

    public function test_a_name_taken_in_the_meantime_moves_on_to_the_next_number(): void
    {
        $order = $this->order();
        Site::factory()->create(['slug' => 'ayse-cicek', 'primary_domain' => 'ayse.example.test']);

        $this->assertSame('ayse-cicek-2.sitehemen.com', $this->launch($order)->site->primary_domain);
    }

    public function test_provisioning_waits_and_continues_without_a_second_start(): void
    {
        $this->build = 'provisioning';
        $order = $this->launch($this->order());
        $this->launch($order);
        $this->assertSame([SiteOrder::LAUNCHING, 'provision', 1], [$order->refresh()->status, $order->currentStep(), $this->calls['start']]);

        $order->site->forceFill(['status' => SiteStatus::Active])->save();
        $this->assertSame(SiteOrder::ACTIVE, $this->launch($order)->status);
        $this->assertSame(1, $this->calls['start']);
    }

    public function test_a_failed_build_stops_and_the_retry_uses_the_same_site(): void
    {
        $this->build = 'error';
        $order = $this->launch($this->order());
        $this->assertSame([SiteOrder::FAILED, 'provision'], [$order->status, $order->currentStep()]);
        $this->launch($order);
        $this->assertSame(1, $this->calls['start']);

        $this->build = 'active';
        $order = $this->retry($order);
        $this->assertSame([SiteOrder::ACTIVE, 2], [$order->status, $order->step('provision')['attempts']]);
        $this->assertSame(1, Site::query()->count());
    }

    public function test_a_refused_start_and_a_crash_are_both_visible_and_repeatable(): void
    {
        $this->build = 'refused';
        $order = $this->launch($this->order());
        $this->assertFailed($order, 'provision', 'Coolify bağlantısı yok.');

        $this->build = 'crash';
        $order = $this->retry($order);
        $this->assertFailed($order, 'provision', 'Beklenmeyen');
        // The raw text of an unknown error stays in the log.
        $this->assertStringNotContainsString('worker killed', (string) json_encode($order->steps));

        $this->build = 'active';
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
    }

    public function test_the_address_is_waited_for_and_given_up_after_two_hours(): void
    {
        $this->answers = false;
        $order = $this->launch($this->order());
        $this->assertSame('address', $order->currentStep());

        $this->travel(SiteLauncher::STALL_MINUTES - 1)->minutes();
        $this->assertSame(SiteOrder::LAUNCHING, $this->launch($order)->status);
        $this->travel(1)->minutes();
        $this->assertFailed($this->launch($order), 'address', 'DNS');

        $this->answers = true;
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
        $this->assertSame(1, $this->calls['start']);
    }

    public function test_without_a_starter_theme_the_order_stops_there_with_a_clear_error(): void
    {
        $this->settings(['starter_theme_id' => null]);
        $order = $this->launch($this->order());
        $this->assertFailed($order, 'theme', 'Başlangıç teması seçilmemiş');

        $this->settings(['starter_theme_id' => 'henuz-yok']);
        $this->assertFailed($this->retry($order), 'theme', 'henuz-yok');
        $this->assertSame(0, $this->calls['assign']);

        $this->settings(['starter_theme_id' => 'baslangic']);
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
        $this->assertSame(1, $this->calls['start']);
    }

    public function test_a_theme_install_is_waited_for_and_its_error_is_shown(): void
    {
        $this->install = 'installing';
        $order = $this->launch($this->order());
        $this->launch($order);
        $this->assertSame(['theme', 1], [$order->refresh()->currentStep(), $this->calls['assign']]);

        SiteThemeInstallation::query()->update(['status' => 'error', 'last_error' => 'Klon alınamadı.']);
        $this->assertFailed($this->launch($order), 'theme', 'Klon alınamadı.');

        $this->install = 'refused';
        $this->assertFailed($this->retry($order), 'theme', 'CMS sürümü eski.');
        $this->install = 'active';
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
    }

    public function test_an_allowed_theme_of_the_cart_is_used(): void
    {
        Theme::factory()->create(['theme_id' => 'cicek']);
        $this->settings(['theme_ids' => ['cicek']]);

        $order = $this->launch($this->order(['meta' => ['theme' => 'cicek']]));
        $this->assertSame(['cicek', 'cicek', null], [$this->assigned, $order->applied_theme, $order->theme_fallback]);
    }

    public function test_any_other_theme_falls_back_to_the_starter_and_the_order_says_so(): void
    {
        Theme::factory()->create(['theme_id' => 'musteri-ozel']);
        $this->settings(['theme_ids' => ['silinmis']]);

        $order = $this->launch($this->order(['meta' => ['theme' => 'musteri-ozel']]));
        $this->assertSame(['baslangic', 'baslangic', 'not_allowed'], [$this->assigned, $order->applied_theme, $order->theme_fallback]);
        $this->actingAs($this->user())->get(route('ops.site-orders.show', $order))->assertSee('data-site-order-theme-fallback', false)->assertSee('musteri-ozel');

        $order = $this->launch($this->order(['order_no' => 'SH-1002', 'payment_no' => 'PAY-9', 'meta' => ['theme' => 'silinmis']]));
        $this->assertSame(['baslangic', 'not_in_catalog'], [$order->applied_theme, $order->theme_fallback]);
    }

    public function test_an_invitation_that_did_not_go_out_is_sent_again_to_the_same_admin(): void
    {
        $this->adminAnswer = AdminAgentResult::failure('Posta yok', 422, 'mail_send_failed');
        $order = $this->launch($this->order());
        $this->assertSame([SiteOrder::LAUNCHING, 'admin_invite'], [$order->status, $order->currentStep()]);

        $this->adminAnswer = null;
        $this->assertSame(SiteOrder::ACTIVE, $this->launch($order)->status);
        $this->assertSame([1, 1], [$this->calls['create'], $this->calls['resend']]);
    }

    public function test_a_refused_admin_stops_the_order(): void
    {
        $this->adminAnswer = AdminAgentResult::failure('Yönetici sınırı doldu.', 422, 'validation_failed');
        $this->assertFailed($this->launch($this->order()), 'admin_invite', 'Yönetici sınırı doldu.');
    }

    public function test_the_welcome_mail_needs_the_software_mail(): void
    {
        PlatformMailSetting::query()->update(['host' => null]);
        $order = $this->launch($this->order());
        $this->assertFailed($order, 'welcome_mail', 'Yazılım e-postası');

        PlatformMailSetting::query()->update(['host' => 'smtp.example.test']);
        $this->assertSame(SiteOrder::ACTIVE, $this->retry($order)->status);
        Mail::assertSentCount(1);
        $this->assertSame(1, $this->calls['create']);
    }

    public function test_a_deleted_site_closes_the_order_instead_of_building_another(): void
    {
        $this->answers = false;
        $order = $this->launch($this->order());
        $order->site->forceDelete();

        $this->assertSame(SiteOrder::CLOSED, $this->launch($order)->status);
        $this->assertSame(0, Site::query()->withTrashed()->count());
    }

    public function test_two_workers_never_work_on_one_order(): void
    {
        $order = $this->order();
        $lock = SiteLauncher::lock($order->id);
        $this->assertTrue($lock->get());
        $this->launch($order);
        $this->assertSame(0, Site::query()->count());
        $lock->release();
        $this->assertSame(SiteOrder::ACTIVE, $this->launch($order)->status);
    }

    public function test_only_hosts_of_orders_count_as_shared_dns(): void
    {
        $order = $this->launch($this->order());

        $this->assertSame('sitehemen.com', SharedDnsZones::covering('www.'.$order->host));
        $this->assertFalse(SharedDnsZones::covers('sitehemen.com'));
        $this->assertFalse(SharedDnsZones::covers('eski.sitehemen.com'));
        $this->assertSame([], ComailDomainProvisioner::eligibleHosts($order->site));
    }

    private function launch(SiteOrder $order): SiteOrder
    {
        app(SiteLauncher::class)->advance($order->id);

        return $order->refresh()->unsetRelation('site');
    }

    private function retry(SiteOrder $order): SiteOrder
    {
        app(SiteLauncher::class)->retry($order, $this->user(), null);

        return $this->launch($order);
    }

    private function assertFailed(SiteOrder $order, string $step, string $error): void
    {
        $this->assertSame([SiteOrder::FAILED, $step], [$order->status, $order->currentStep()]);
        $this->assertStringContainsString($error, $order->step($step)['error']);
    }
}
