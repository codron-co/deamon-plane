<?php

namespace Tests\Feature\MailCustomers;

use App\Enums\SiteStatus;
use App\Jobs\EnsureComailDomainJob;
use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Models\SiteDomain;
use App\Services\Comail\ComailDns;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailcowException;
use App\Services\MailCustomers\MailCustomerCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\TestCase;

class MailCustomerCreatorTest extends TestCase
{
    use BillingTestHelpers;
    use RefreshDatabase;

    private const DOMAIN = 'ceyizyolu.test';

    private const CM2_KEY = 'v=DKIM1;k=rsa;t=s;s=email;p=MIIBcm2key';

    private MailPackage $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpComail();
        $this->package = $this->starterPackage();
    }

    public function test_a_new_domain_is_added_with_the_package_limits(): void
    {
        $customer = $this->create();

        $this->assertTrue($customer->fresh()->isMailOnly());
        $this->assertSame(SiteStatus::Active, $customer->status);
        $this->assertSame('ceyizyolu-test', $customer->slug);
        $this->assertSame(self::DOMAIN, $customer->primary_domain);
        $this->assertSame((string) $this->package->id, (string) $customer->mail_package_id);
        $this->assertFalse($customer->hasAgentSecret());
        $this->assertNull($customer->coolify_app_uuid);
        $this->assertSame(0, SiteDomain::query()->count());

        $domain = $this->mailcow->domains[self::DOMAIN];
        $this->assertSame((int) $this->package->mailbox_limit, $domain['mailboxes']);
        $this->assertSame((int) $this->package->storage_mb, $domain['quota']);
        $this->assertSame(1, $domain['active']);

        $row = $customer->comailDomains()->sole();
        $this->assertTrue($row->is_primary && $row->isActive() && $row->isMailcowActive());
        $this->assertSame('dkim', $row->dkim_selector);
        $this->assertSame((int) $this->package->rate_limit_per_hour, $row->rate_limit_applied);
        // No DNS is written and no CMS is configured.
        $this->assertSame([], $this->cloudflare->writes);
        $this->assertSame([], $this->configurePushes);
    }

    public function test_an_existing_inactive_domain_is_adopted_without_any_write(): void
    {
        $this->existingDomain();
        $before = [$this->mailcow->domains, $this->mailcow->dkim, $this->mailcow->rateLimits];

        $row = $this->create()->comailDomains()->sole();

        $this->assertSame([], $this->mailcow->paths('POST'));
        $this->assertSame($before, [$this->mailcow->domains, $this->mailcow->dkim, $this->mailcow->rateLimits]);
        $this->assertTrue($row->isActive());
        $this->assertFalse($row->isMailcowActive());
        $this->assertSame('cm2', $row->dkim_selector);
        $this->assertSame(self::CM2_KEY, $row->dkim_txt);
        $this->assertNull($row->rate_limit_applied);
        $this->assertNull($row->last_error);
    }

    public function test_an_existing_active_domain_keeps_its_mailboxes_and_state(): void
    {
        $this->existingDomain(['active' => 1]);
        $this->mailcow->addMailbox('info@'.self::DOMAIN);

        $row = $this->create()->comailDomains()->sole();

        $this->assertTrue($row->isMailcowActive());
        $this->assertSame([], $this->mailcow->paths('POST'));
        $this->assertArrayHasKey('info@'.self::DOMAIN, $this->mailcow->mailboxes);
    }

    public function test_a_missing_dkim_key_is_reported_and_never_created(): void
    {
        $this->existingDomain();
        unset($this->mailcow->dkim[self::DOMAIN]);

        $row = $this->create()->comailDomains()->sole();

        $this->assertSame([], $this->mailcow->paths('POST'));
        $this->assertStringContainsString('DKIM', (string) $row->last_error);
        $this->assertNull($row->dkim_selector);
        $this->assertNotContains('dkim', array_column(app(ComailDns::class)->plan($row), 'key'));

        // The key was made by hand later: reading the domain again picks it up.
        $this->existingDomain();
        $row = app(ComailDomainProvisioner::class)->ensure($row->site, self::DOMAIN, true, adopt: true);
        $this->assertSame('cm2', $row->dkim_selector);
        $this->assertNull($row->last_error);
        $this->assertSame([], $this->mailcow->paths('POST'));
    }

    public function test_adoption_revokes_only_the_site_smtp_passwords_of_a_former_site(): void
    {
        $this->existingDomain(['active' => 1]);
        $address = 'info@'.self::DOMAIN;
        $this->mailcow->addMailbox($address);
        foreach ([1 => 'Outlook', 2 => 'eski.test site SMTP (Deamon) 01ARZ3NDEKTSV4RRFFQ69G5FAV.abc123'] as $id => $name) {
            $this->mailcow->appPasswords[$id] = ['id' => $id, 'name' => $name, 'mailbox' => $address, 'app_passwd' => 'x'];
        }

        $this->create();

        $this->assertSame(['Outlook'], array_values(array_column($this->mailcow->appPasswords, 'name')));
        $this->assertSame(['/delete/app-passwd'], $this->mailcow->paths('POST'));
    }

    public function test_the_dns_check_expects_the_adopted_selector(): void
    {
        $this->existingDomain();
        $row = $this->create()->comailDomains()->sole();
        $leftover = 'dkim._domainkey.'.self::DOMAIN;
        $this->resolver->set('TXT', $leftover, [['value' => 'v=DKIM1; k=rsa; p=OLDKEY']]);

        $result = app(ComailDns::class)->check($row);
        $dkim = collect($result['records'])->where('key', 'dkim');
        $this->assertCount(1, $dkim);
        $this->assertSame('cm2._domainkey.'.self::DOMAIN, $dkim->first()['name']);
        $this->assertSame('missing', $dkim->first()['status']);
        $this->assertNotContains($leftover, array_column($result['records'], 'name'));

        $this->resolver->set('TXT', 'cm2._domainkey.'.self::DOMAIN, [['value' => self::CM2_KEY]]);
        $result = app(ComailDns::class)->check($row);
        $this->assertSame('ok', collect($result['records'])->firstWhere('key', 'dkim')['status']);
    }

    public function test_no_later_path_switches_an_inactive_domain_on(): void
    {
        config(['ops.comail.rate_limits_enforced' => true]);
        $this->existingDomain();
        $customer = $this->create();
        $row = $customer->comailDomains()->sole();
        $provisioner = app(ComailDomainProvisioner::class);

        $provisioner->applyLimits($customer);
        $provisioner->syncRouting($row, true);
        $provisioner->ensure($customer, self::DOMAIN, true);
        EnsureComailDomainJob::dispatchSync((string) $customer->id, self::DOMAIN);
        // The MX already points here: the check switches the routing, not the domain.
        $this->resolver->set('MX', self::DOMAIN, [['target' => 'mail.example.test']]);
        app(ComailDns::class)->check($row);

        $this->assertSame(0, $this->mailcow->domains[self::DOMAIN]['active']);
        foreach ($this->mailcow->calls as $call) {
            if ($call['path'] === '/edit/domain') {
                $this->assertArrayNotHasKey('active', $call['body']['attr']);
            }
        }
        // The package limits did follow; the hand-set send limit did not move.
        $this->assertSame((int) $this->package->mailbox_limit, $this->mailcow->domains[self::DOMAIN]['mailboxes']);
        $this->assertSame(['value' => '75', 'frame' => 'h'], $this->mailcow->rateLimits[self::DOMAIN]);
        $this->assertFalse($row->fresh()->isMailcowActive());
    }

    public function test_a_closed_cms_domain_stays_closed_on_a_resync(): void
    {
        $site = $this->comailSite();
        $row = $this->comailDomain($site);
        $provisioner = app(ComailDomainProvisioner::class);
        $provisioner->setActive($row, false);

        $provisioner->ensure($site, 'acme.test', true);
        $this->assertSame(0, $this->mailcow->domains['acme.test']['active']);

        // Without the closed mark a CMS domain is switched on as before.
        $row->forceFill(['mailcow_active' => true])->save();
        $provisioner->ensure($site, 'acme.test', true);
        $this->assertSame(1, $this->mailcow->domains['acme.test']['active']);
    }

    public function test_the_mx_does_not_move_to_a_switched_off_domain(): void
    {
        $this->cloudflareAccount();
        $this->cloudflare->zone(self::DOMAIN);
        $this->existingDomain();
        $row = $this->create()->comailDomains()->sole();

        try {
            app(ComailDns::class)->activate($row);
            $this->fail('The MX moved.');
        } catch (ComailException $exception) {
            $this->assertSame('domain_inactive', $exception->error);
        }
        $this->assertSame([], $this->cloudflare->writes);

        app(ComailDns::class)->apply($row);
        $this->assertSame([], $this->cloudflare->at(self::DOMAIN, 'MX'));
        $this->assertCount(1, $this->cloudflare->at('cm2._domainkey.'.self::DOMAIN, 'TXT'));

        $this->mailcow->addMailbox('info@'.self::DOMAIN);
        app(ComailDomainProvisioner::class)->setActive($row, true);
        app(ComailDns::class)->activate($row);
        $this->assertCount(1, $this->cloudflare->at(self::DOMAIN, 'MX'));
    }

    public function test_set_active_needs_an_open_mailbox(): void
    {
        $this->existingDomain();
        $row = $this->create()->comailDomains()->sole();
        $provisioner = app(ComailDomainProvisioner::class);

        $refused = function () use ($provisioner, $row): void {
            try {
                $provisioner->setActive($row, true);
                $this->fail('The domain was switched on.');
            } catch (ComailException $exception) {
                $this->assertSame('domain_without_mailboxes', $exception->error);
            }
            $this->assertSame(0, $this->mailcow->domains[self::DOMAIN]['active']);
            $this->assertFalse($row->fresh()->isMailcowActive());
        };

        $refused();
        $this->mailcow->addMailbox('info@'.self::DOMAIN);
        $this->mailcow->mailboxes['info@'.self::DOMAIN]['active_int'] = 0;
        $refused();
        $this->mailcow->mailboxes['info@'.self::DOMAIN]['active_int'] = 1;

        // The MX is still at the old provider: other addresses must be relayed there.
        $this->resolver->set('MX', self::DOMAIN, [['target' => 'mx.old.test']]);
        $provisioner->setActive($row, true);
        $this->assertSame(1, $this->mailcow->domains[self::DOMAIN]['active']);
        $this->assertSame(1, $this->mailcow->domains[self::DOMAIN]['relay_unknown_only']);
        $this->assertTrue($row->fresh()->isMailcowActive());

        $provisioner->setActive($row, false);
        $this->assertSame(0, $this->mailcow->domains[self::DOMAIN]['active']);
        $this->assertFalse($row->fresh()->isMailcowActive());
    }

    public function test_a_mailcow_failure_leaves_no_customer(): void
    {
        foreach (['/get/domain', '/add/domain', '/get/dkim'] as $path) {
            $this->mailcow->domains = [];
            $this->mailcow->failOn = [$path => ['type' => 'danger', 'msg' => ['access_denied']]];
            if ($path !== '/add/domain') {
                $this->mailcow->httpStatus = $path === '/get/domain' ? 500 : null;
            }
            if ($path === '/get/dkim') {
                // A domain that answers, but whose key cannot be read or made.
                $this->mailcow->failOn['/add/dkim'] = ['type' => 'danger', 'msg' => ['access_denied']];
            }
            try {
                $this->create();
                $this->fail('No failure for '.$path);
            } catch (MailcowException) {
                $this->assertSame(0, Site::withMail()->withTrashed()->count(), $path);
                $this->assertSame(0, SiteComailDomain::query()->count(), $path);
            }
            $this->mailcow->httpStatus = null;
        }

        $this->mailcow->failOn = [];
        $this->assertTrue($this->create()->exists);
    }

    public function test_without_a_comail_server_nothing_is_created(): void
    {
        MailServer::query()->delete();

        $this->assertRefused('comail_not_configured');
        $this->assertSame(0, Site::withMail()->count());
    }

    public function test_a_domain_held_by_any_site_or_customer_is_refused(): void
    {
        $archived = $this->comailSite(self::DOMAIN);
        $archived->delete();
        $this->assertRefused('domain_taken');
        $archived->forceDelete();

        $alias = $this->comailSite('acme.test');
        $alias->domains()->create(['domain' => 'www.'.self::DOMAIN, 'is_primary' => false, 'is_www' => true, 'is_temporary' => false]);
        $this->assertRefused('domain_taken');
        $alias->domains()->delete();

        $this->comailDomain($alias, self::DOMAIN);
        $this->assertRefused('domain_taken');
        SiteComailDomain::query()->delete();
        $this->mailcow->domains = $this->mailcow->dkim = [];

        $this->create();
        $this->assertRefused('domain_taken');
        $this->assertSame(1, Site::mailOnly()->count());
    }

    public function test_hosts_that_cannot_take_mail_are_refused(): void
    {
        foreach (['www.ceyizyolu.test', 'demo.codron.co', 'localhost', 'ceyiz yolu.test', ''] as $domain) {
            $this->assertRefused('validation_failed', $domain);
        }
        $this->assertSame(0, Site::withMail()->count());
        $this->assertSame([], $this->mailcow->calls);
    }

    public function test_the_slug_moves_on_when_taken(): void
    {
        Site::factory()->create(['slug' => 'ceyizyolu-test']);

        $this->assertSame('ceyizyolu-test-2', $this->create()->slug);
    }

    private function create(string $domain = self::DOMAIN): Site
    {
        return app(MailCustomerCreator::class)->create('Çeyiz Yolu', $domain, $this->package);
    }

    private function assertRefused(string $error, string $domain = self::DOMAIN): void
    {
        try {
            $this->create($domain);
            $this->fail('Accepted: '.$domain);
        } catch (ComailException $exception) {
            $this->assertSame($error, $exception->error, $domain);
        }
    }

    /**
     * Set up by hand on mailcow: switched off, own selector, own send limit.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function existingDomain(array $attributes = []): void
    {
        $this->mailcow->domains[self::DOMAIN] = $attributes + ['domain_name' => self::DOMAIN, 'active' => 0, 'mailboxes' => 50, 'quota' => 51200];
        $this->mailcow->dkim[self::DOMAIN] = ['dkim_txt' => self::CM2_KEY, 'dkim_selector' => 'cm2'];
        $this->mailcow->rateLimits[self::DOMAIN] = ['value' => '75', 'frame' => 'h'];
    }
}
