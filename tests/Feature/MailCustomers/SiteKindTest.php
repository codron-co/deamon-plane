<?php

namespace Tests\Feature\MailCustomers;

use App\Jobs\ApplyComailPackageJob;
use App\Jobs\ConfigureSiteComailJob;
use App\Jobs\EnsureComailDomainJob;
use App\Jobs\ExpireMailSubscriptionsJob;
use App\Jobs\ReconcileComailPushJob;
use App\Jobs\RevokeComailSmtpPasswordsJob;
use App\Jobs\SendComailWelcomeMailJob;
use App\Mail\ComailWelcomeMail;
use App\Mcp\McpException;
use App\Mcp\McpModels;
use App\Models\AuditLog;
use App\Models\MailOrder;
use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\MailSubscription;
use App\Models\OpsNotification;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Models\Theme;
use App\Services\Billing\MailBilling;
use App\Services\Billing\PayLink;
use App\Services\Cloudflare\CloudflareApiException;
use App\Services\Cloudflare\CloudflareZoneService;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailSiteConfigurer;
use App\Services\Comail\ComailWebmailSso;
use App\Services\Comail\MailcowClient;
use App\Services\Sites\SiteDomainSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\Feature\Comail\Support\FakeMailcow;
use Tests\TestCase;

class SiteKindTest extends TestCase
{
    use BillingTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBilling();
        $this->billingSettings(['grace_days' => 7]);
    }

    public function test_site_queries_and_route_binding_skip_a_mail_customer(): void
    {
        $customer = $this->mailCustomer();
        $site = $this->comailSite();

        $this->assertSame([$site->id], Site::query()->pluck('id')->all());
        $this->assertNull(Site::withTrashed()->find($customer->id));
        $this->assertEqualsCanonicalizing([$site->id, $customer->id], Site::withMail()->pluck('id')->all());
        $this->assertSame([$customer->id], Site::mailOnly()->pluck('id')->all());
        $this->assertTrue($customer->fresh()->isMailOnly());
        $this->assertFalse($site->fresh()->isMailOnly());
        $this->assertSame(Site::KIND_CMS, (new Site)->newQueryWithoutScopes()->find($site->id)->kind);

        $this->actingAs($this->opsUser())->get('/sites/'.$customer->id)->assertNotFound();
        $this->get('/sites/'.$site->id)->assertOk();
    }

    public function test_an_archived_mail_customer_is_reachable_only_through_the_mail_queries(): void
    {
        $customer = $this->mailCustomer();
        $customer->delete();

        $this->assertNull(Site::onlyTrashed()->first());
        $this->assertNull(Site::withMail()->first());
        $this->assertTrue(Site::withMail()->onlyTrashed()->first()->is($customer));
    }

    public function test_a_mail_customer_gets_no_cms_verdict_and_no_mcp_site_tool(): void
    {
        $customer = $this->mailCustomer(['last_health_payload' => ['ok' => false], 'last_health_at' => now()])->fresh();

        $this->assertFalse((bool) $customer->health_unhealthy);
        $this->assertFalse((bool) $customer->app_has_issues);

        foreach ([$customer->id, $customer->slug, $customer->primary_domain] as $ref) {
            try {
                McpModels::site($ref, withTrashed: true);
                $this->fail('A mail customer must not resolve as a site.');
            } catch (McpException $exception) {
                $this->assertStringContainsString('No site matches', $exception->getMessage());
            }
        }
    }

    public function test_mail_relations_and_the_audit_subject_resolve_a_mail_customer(): void
    {
        $customer = $this->mailCustomer();
        $row = $this->comailDomain($customer, 'ceyiz.test');
        $package = $this->starterPackage();
        $customer->forceFill(['mail_package_id' => $package->id])->save();
        $order = $this->order($customer, $package);
        $subscription = $this->subscription($customer, $package, now()->addMonth());
        $notification = OpsNotification::query()->create([
            'site_id' => $customer->id, 'notification_key' => 'comail_rate_limited', 'recipient' => 'ops@codron.test',
            'subject' => 'x', 'body' => 'x', 'status' => OpsNotification::STATUS_PENDING,
        ]);
        $customer->auditLogs()->create(['action' => 'comail.domain_enrolled']);
        $package->auditLogs()->create(['action' => 'mail_package.updated']);

        foreach ([$row, $order, $subscription, $notification] as $model) {
            $this->assertTrue($model->fresh()->site->is($customer), $model::class);
            $this->assertTrue($model->newQuery()->with('site')->find($model->getKey())->site->is($customer), $model::class);
            $this->assertTrue($model->newQuery()->whereHas('site')->exists(), $model::class);
        }
        $this->assertTrue(AuditLog::query()->where('action', 'comail.domain_enrolled')->first()->subject->is($customer));
        $eager = AuditLog::query()->with('subject')->orderBy('id')->get()->keyBy('action');
        $this->assertTrue($eager['comail.domain_enrolled']->subject->is($customer));
        $this->assertTrue($eager['mail_package.updated']->subject->is($package));
        $this->assertSame(1, $package->sites()->count());

        // An archived customer still owns its order, notification and audit rows.
        $customer->delete();
        $this->assertTrue($notification->fresh()->site->is($customer));
        $this->assertTrue(MailOrder::query()->with(['site' => fn ($sites) => $sites->withTrashed()])->first()->site->is($customer));
    }

    public function test_the_cms_mail_api_refuses_a_mail_customer(): void
    {
        $customer = Site::factory()->withSecrets()->mailOnly()->create(['primary_domain' => 'ceyiz.test']);
        $this->comailDomain($customer, 'ceyiz.test');

        $this->signed('GET', '/overview', $customer)->assertUnauthorized();
    }

    public function test_no_scheduled_job_calls_coolify_or_an_agent_for_a_mail_customer(): void
    {
        // The worst case: CMS columns somebody left on the row.
        $customer = Site::factory()->withSecrets()->mailOnly()->create([
            'primary_domain' => 'ceyiz.test',
            'agent_base_url' => 'https://ceyiz.test',
            'coolify_app_uuid' => 'app-uuid-1',
        ]);
        $this->comailDomain($customer, 'ceyiz.test');

        preg_match_all('/Schedule::job\(new (\w+)\)/', (string) file_get_contents(base_path('routes/console.php')), $jobs);
        $this->assertGreaterThan(10, count($jobs[1]));
        foreach ($jobs[1] as $job) {
            dispatch_sync(new ("App\\Jobs\\{$job}"));
        }
        foreach (['ops:watchdog', 'ops:snapshot-fleet', 'scraper:renew-periods', 'scraper:release-stale'] as $command) {
            Artisan::call($command);
        }

        $foreign = Http::recorded(static fn (Request $request): bool => ! str_starts_with($request->url(), FakeMailcow::BASE));
        $this->assertSame([], $foreign->map(static fn (array $pair): string => $pair[0]->url())->all());
        $this->assertSame([], $this->configurePushes);
        $this->assertNull($customer->fresh()->comail_configure_failed_at);

        // Control: the same row as a CMS site is contacted.
        $customer->forceFill(['kind' => Site::KIND_CMS])->save();
        dispatch_sync(new ReconcileComailPushJob);
        $this->assertCount(1, $this->configurePushes);
    }

    public function test_the_configurer_dispatches_nothing_for_a_mail_customer(): void
    {
        Queue::fake();
        $customer = Site::factory()->withSecrets()->mailOnly()->create();

        app(ComailSiteConfigurer::class)->queue($customer);
        $result = app(ComailSiteConfigurer::class)->sync($customer);
        Queue::assertNotPushed(ConfigureSiteComailJob::class);
        $this->assertNotSame('ok', $result->status);

        app(ComailSiteConfigurer::class)->queue($this->comailSite());
        Queue::assertPushed(ConfigureSiteComailJob::class, 1);
    }

    public function test_a_new_cms_site_cannot_take_the_slug_or_a_domain_of_a_mail_customer(): void
    {
        $customer = $this->mailCustomer(['slug' => 'ceyiz']);
        $this->comailDomain($customer, 'ceyiz.test');
        $this->comailDomain($customer, 'ikinci.test', ['is_primary' => false]);
        $this->actingAs($this->opsUser());

        foreach (['live', 'archived'] as $state) {
            if ($state === 'archived') {
                $customer->delete();
            }
            $this->post(route('ops.sites.store'), ['name' => 'X', 'slug' => 'ceyiz', 'domain' => 'ceyiz.test', 'channel' => 'beta'])
                ->assertSessionHasErrors(['slug', 'domain']);
            $this->post(route('ops.sites.store'), ['name' => 'X', 'slug' => 'baska', 'domain' => 'ikinci.test', 'channel' => 'beta'])
                ->assertSessionHasErrors(['domain']);
        }
        $this->assertSame(0, Site::query()->count());
    }

    public function test_an_existing_site_cannot_take_a_domain_of_a_mail_customer(): void
    {
        $customer = $this->mailCustomer();
        $site = $this->comailSite();
        $this->actingAs($this->opsUser());

        $this->post(route('ops.sites.domains.store', $site), ['domain' => 'ceyiz.test'])->assertSessionHasErrors('domain');
        $this->post(route('ops.domains.store'), ['domain' => 'ceyiz.test', 'site_id' => $site->id])->assertSessionHasErrors('domain');
        // A raw exists rule would accept the customer as a site.
        $this->post(route('ops.domains.store'), ['domain' => 'yeni.test', 'site_id' => $customer->id])->assertSessionHasErrors('site_id');

        $this->expectException(ValidationException::class);
        app(SiteDomainSync::class)->sync($site, 'acme.test', ['ceyiz.test']);
    }

    public function test_a_theme_cannot_be_granted_to_a_mail_customer(): void
    {
        $customer = $this->mailCustomer();
        $theme = Theme::factory()->create();

        $this->actingAs($this->opsUser())
            ->post(route('ops.themes.access.store', $theme), ['site_id' => $customer->id])
            ->assertSessionHasErrors('site_id');
        $this->assertDatabaseCount('theme_site_access', 0);
    }

    public function test_the_package_job_applies_limits_and_a_package_edit_reaches_a_mail_customer(): void
    {
        $package = $this->starterPackage();
        $customer = $this->mailCustomer(['mail_package_id' => $package->id]);
        $this->comailDomain($customer, 'ceyiz.test');

        ApplyComailPackageJob::dispatchSync((string) $customer->id);
        $this->assertSame((int) $package->mailbox_limit, $this->mailcow->domains['ceyiz.test']['mailboxes']);

        Queue::fake();
        $this->actingAs($this->opsUser());
        $this->put(route('ops.mail-packages.update', $package), [
            'name' => $package->name, 'slug' => $package->slug, 'mailbox_limit' => 7, 'storage_mb' => $package->storage_mb,
            'mailbox_max_quota_mb' => $package->mailbox_max_quota_mb, 'alias_limit' => $package->alias_limit,
            'rate_limit_per_hour' => $package->rate_limit_per_hour, 'currency' => 'TRY', 'is_active' => 1, 'sort' => 1,
        ])->assertSessionHasNoErrors();
        Queue::assertPushed(ApplyComailPackageJob::class, fn (ApplyComailPackageJob $job): bool => $job->siteId === (string) $customer->id);

        // In use: the package cannot be deleted under the customer.
        $this->delete(route('ops.mail-packages.destroy', $package));
        $this->assertModelExists($package);
    }

    public function test_the_enroll_job_works_for_a_mail_customer_without_a_configure_push(): void
    {
        $customer = Site::factory()->withSecrets()->mailOnly()->create(['primary_domain' => 'ceyiz.test']);

        EnsureComailDomainJob::dispatchSync((string) $customer->id, 'ceyiz.test');

        $this->assertTrue($customer->comailDomains()->first()->isActive());
        $this->assertSame([], $this->configurePushes);
    }

    public function test_a_paid_order_sets_the_package_and_expiry_resets_it(): void
    {
        $package = $this->starterPackage();
        $customer = $this->mailCustomer();
        $this->comailDomain($customer, 'ceyiz.test');
        $order = $this->order($customer, $package);

        $this->assertTrue(app(MailBilling::class)->markPaid($order, [], 'ops'));
        $this->assertSame((string) $package->id, (string) $customer->fresh()->mail_package_id);
        $this->assertSame((int) $package->mailbox_limit, $this->mailcow->domains['ceyiz.test']['mailboxes']);

        $this->travel(2)->months();
        ExpireMailSubscriptionsJob::dispatchSync();
        ExpireMailSubscriptionsJob::dispatchSync();
        $this->assertNull($customer->fresh()->mail_package_id);
        $this->assertSame((int) MailPackage::default()->mailbox_limit, $this->mailcow->domains['ceyiz.test']['mailboxes']);

        foreach (['comail.order_paid', 'comail.subscription_grace', 'comail.subscription_expired'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->where('subject_id', $customer->id)->exists(), $action);
        }
    }

    public function test_the_pay_page_and_the_return_url_work_for_a_mail_customer(): void
    {
        config(['ops.mail_portal.host' => 'posta.example.test']);
        $customer = $this->mailCustomer();
        $order = $this->order($customer, $this->starterPackage());

        $this->get(route('pay.show', ['order' => $order->id, 'token' => PayLink::token($order)]))->assertOk()->assertSee('ceyiz.test');
        $this->assertSame('https://posta.example.test/paket', MailBilling::allowedReturnUrl($customer, 'https://posta.example.test/paket'));
        $this->assertNull(MailBilling::allowedReturnUrl($this->comailSite(), 'https://posta.example.test/paket'));
    }

    public function test_welcome_mail_and_webmail_sso_work_for_a_mail_customer(): void
    {
        Mail::fake();
        PlatformMailSetting::query()->create([
            'enabled' => true, 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'mailer@example.test', 'password' => 'smtp-secret', 'from_address' => 'noreply@example.test',
        ]);
        $customer = $this->mailCustomer();
        $row = $this->comailDomain($customer, 'ceyiz.test');
        $this->mailcow->addMailbox('info@ceyiz.test');

        SendComailWelcomeMailJob::dispatchSync('info@ceyiz.test', 'Ayşe');
        Mail::assertSent(ComailWelcomeMail::class, 1);

        $client = MailcowClient::forComail();
        $this->assertNotNull((new ComailDirectory($customer, $client))->mailbox('info@ceyiz.test'));
        $login = app(ComailWebmailSso::class)->issue(MailServer::comail(), $client, 'info@ceyiz.test');
        $this->assertSame('info@ceyiz.test', app(ComailWebmailSso::class)->redeem($login['token'])['username']);
        $this->assertTrue($row->fresh()->site->is($customer));
    }

    public function test_purge_revokes_the_smtp_passwords_and_leaves_no_rows(): void
    {
        $customer = $this->mailCustomer();
        $this->comailDomain($customer, 'ceyiz.test');
        Queue::fake();

        $customer->forceDelete();

        Queue::assertPushed(RevokeComailSmtpPasswordsJob::class, fn ($job): bool => $job->siteId === (string) $customer->id && $job->domains === ['ceyiz.test']);
        $this->assertSame(0, SiteComailDomain::query()->count());
    }

    public function test_ops_mail_pages_name_the_customer_without_a_link_to_a_missing_site_page(): void
    {
        $customer = $this->mailCustomer(['name' => 'Çeyiz Yolu']);
        $row = $this->comailDomain($customer, 'ceyiz.test');
        $this->mailcow->addMailbox('info@ceyiz.test');
        $order = $this->order($customer, $this->starterPackage());
        $customer->auditLogs()->create(['action' => 'comail.domain_enrolled']);
        $audit = AuditLog::query()->where('action', 'comail.domain_enrolled')->firstOrFail();
        $this->actingAs($this->opsUser());

        foreach ([
            route('ops.comail.mailboxes'),
            route('ops.mail-servers.show', MailServer::comail()),
            route('ops.billing.orders.show', $order),
            route('ops.activity'),
            route('ops.activity.audits.show', $audit),
        ] as $url) {
            $this->get($url)->assertOk()->assertSee('Çeyiz Yolu')->assertDontSee('/sites/'.$customer->id);
        }
        $expected = Route::has('ops.mail-customers.show') ? route('ops.mail-customers.show', $customer) : null;
        $this->assertSame($expected, $row->site->opsUrl('#site-comail'));
    }

    public function test_a_cloudflare_zone_that_carries_a_mail_customer_is_not_deleted(): void
    {
        $account = $this->cloudflareAccount();
        $this->mailCustomer();
        $zoneId = md5('ceyiz.test');
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['https://api.cloudflare.com/client/v4/zones/'.$zoneId => Http::response([
            'success' => true,
            'result' => ['id' => $zoneId, 'name' => 'ceyiz.test', 'account' => ['id' => $account->account_id]],
        ])]);

        try {
            app(CloudflareZoneService::class)->deleteZone($account, $zoneId);
            $this->fail('The zone was deleted.');
        } catch (CloudflareApiException $exception) {
            $this->assertSame(__('cloudflare.errors.zone_in_use'), $exception->getMessage());
        }
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'DELETE');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function mailCustomer(array $attributes = []): Site
    {
        return Site::factory()->mailOnly()->create($attributes + ['primary_domain' => 'ceyiz.test']);
    }

    private function order(Site $customer, MailPackage $package): MailOrder
    {
        return MailOrder::query()->create([
            'site_id' => $customer->id, 'mail_package_id' => $package->id, 'period' => 'monthly', 'kind' => MailOrder::KIND_NEW,
            'amount' => '99.90', 'currency' => 'TRY', 'method' => MailOrder::METHOD_EFT, 'status' => MailOrder::STATUS_AWAITING_TRANSFER,
            'reference' => MailOrder::newReference(), 'billing' => $this->billingDetails(), 'expires_at' => now()->addDays(7),
        ]);
    }

    private function subscription(Site $customer, MailPackage $package, mixed $end): MailSubscription
    {
        return MailSubscription::query()->create([
            'site_id' => $customer->id, 'mail_package_id' => $package->id, 'period' => 'monthly',
            'status' => MailSubscription::STATUS_ACTIVE, 'current_period_start' => now()->subMonth(), 'current_period_end' => $end,
        ]);
    }
}
