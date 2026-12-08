<?php

namespace Tests\Feature\Comail;

use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Jobs\EnsureComailDomainJob;
use App\Models\Deployment;
use App\Services\Cloudflare\CloudflareApiException;
use App\Services\Cloudflare\SharedDnsZones;
use App\Services\Comail\ComailDns;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Coolify\Dto\CoolifyDeployment;
use App\Services\Sites\SiteProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\TestCase;

/**
 * Shared demo / test zones (sitedemo.tr, testdomain.tr) never get CoMail mail
 * records: demos send no mail and one Free zone holds only 200 records.
 */
class ComailSharedZoneTest extends TestCase
{
    use ComailTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpComail();
    }

    public function test_default_shared_zones_are_the_demo_and_test_domains(): void
    {
        $this->assertSame(['sitedemo.tr', 'testdomain.tr'], SharedDnsZones::all());
        $this->assertSame('sitedemo.tr', SharedDnsZones::covering('https://Makine-Tarim2.sitedemo.tr/'));
        $this->assertTrue(SharedDnsZones::covers('www.deamon.testdomain.tr'));
        $this->assertFalse(SharedDnsZones::covers('notsitedemo.tr'));
        $this->assertFalse(SharedDnsZones::covers('firma.com.tr'));
    }

    public function test_shared_zones_come_from_the_setting(): void
    {
        config(['ops.cloudflare.shared_zones' => ' Demo.Example , ']);

        $this->assertSame(['demo.example'], SharedDnsZones::all());
        $this->assertTrue(SharedDnsZones::covers('a.demo.example'));
        $this->assertFalse(SharedDnsZones::covers('a.sitedemo.tr'));
    }

    public function test_demo_and_test_sites_are_never_enrolled(): void
    {
        Queue::fake();
        $demo = $this->comailSite('makine-tarim2.sitedemo.tr');
        $test = $this->comailSite('deamon.testdomain.tr');

        $this->assertSame([], ComailDomainProvisioner::eligibleHosts($demo));
        $this->assertFalse(EnsureComailDomainJob::dispatchForPrimary($demo));
        $this->assertFalse(EnsureComailDomainJob::dispatchForPrimary($test));
        Queue::assertNotPushed(EnsureComailDomainJob::class);
    }

    public function test_provision_success_on_a_demo_zone_queues_no_mail_domain(): void
    {
        Queue::fake();
        $site = $this->comailSite('makine-tarim2.sitedemo.tr');
        $deployment = Deployment::factory()->create([
            'site_id' => $site->id,
            'status' => DeploymentStatus::InProgress,
            'trigger' => DeploymentTrigger::Manual,
        ]);

        app(SiteProvisioner::class)->markSucceeded($site, $deployment, new CoolifyDeployment('dep-1', 'finished', null, null, []));

        Queue::assertNotPushed(EnsureComailDomainJob::class);
    }

    public function test_customer_domain_is_still_enrolled_and_gets_mail_records(): void
    {
        Queue::fake();
        $this->cloudflareAccount();
        $this->cloudflare->zone('acme.test');
        $site = $this->comailSite('acme.test');

        $this->assertTrue(EnsureComailDomainJob::dispatchForPrimary($site));
        Queue::assertPushed(EnsureComailDomainJob::class, fn (EnsureComailDomainJob $job): bool => $job->domain === 'acme.test');

        $row = $this->comailDomain($site, 'acme.test');
        $this->assertTrue(app(ComailDns::class)->applyIfManaged($row));
        $this->assertSame(['mail.example.test'], array_column($this->cloudflare->at('acme.test', 'MX'), 'content'));
    }

    public function test_a_row_enrolled_on_a_demo_zone_before_is_left_alone(): void
    {
        $this->cloudflareAccount();
        $this->cloudflare->zone('sitedemo.tr');
        $site = $this->comailSite('eski.sitedemo.tr');
        $row = $this->comailDomain($site, 'eski.sitedemo.tr');

        $this->assertFalse(app(ComailDns::class)->applyIfManaged($row));
        $this->assertFalse(app(ComailDns::class)->isManaged($row));

        $this->signed('POST', '/domains/eski.sitedemo.tr/dns', $site)
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');
        $this->signed('POST', '/domains/eski.sitedemo.tr/activate', $site)->assertStatus(422);

        // Nothing written, nothing deleted.
        $this->assertSame([], $this->cloudflare->writes);
    }

    public function test_record_quota_error_is_recognised_and_explained(): void
    {
        app()->setLocale('tr');
        $payload = ['success' => false, 'errors' => [['code' => 81045, 'message' => 'Record quota exceeded.']]];
        $raw = new CloudflareApiException(
            CloudflareApiException::operatorMessage('Record quota exceeded.', $payload),
            400,
            $payload,
        );

        $this->assertTrue($raw->isRecordQuotaExceeded());
        $this->assertStringContainsString('kayıt kotası doldu', $raw->getMessage());

        $named = $raw->withRecordQuotaZone('sitedemo.tr');
        $this->assertTrue($named->isRecordQuotaExceeded());
        $this->assertStringContainsString('(zone sitedemo.tr)', $named->getMessage());
        $this->assertSame('Record quota exceeded.', $named->cloudflareMessage());

        $other = new CloudflareApiException('x', 400, ['errors' => [['code' => 81053, 'message' => 'Record already exists.']]]);
        $this->assertFalse($other->isRecordQuotaExceeded());
    }
}
