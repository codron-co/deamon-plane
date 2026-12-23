<?php

namespace Tests\Feature\Comail;

use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Models\SiteDomain;
use App\Services\Comail\ComailDirectory;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailLimits;
use App\Services\Comail\ComailMailboxService;
use App\Services\Comail\ComailPackageLock;
use App\Services\Comail\MailcowClient;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\TestCase;

/**
 * Two requests at once never exceed a package: check and write run under one lock per site.
 */
class ComailPackageLockTest extends TestCase
{
    use BillingTestHelpers;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
        config(['ops.comail.lock_wait_seconds' => 0]);
        $this->site = $this->comailSite();
        $this->comailDomain($this->site);
        $package = $this->starterPackage();
        $package->forceFill(['mailbox_limit' => 2, 'alias_limit' => 1, 'domain_limit' => 1, 'storage_mb' => 3000, 'mailbox_max_quota_mb' => 3000])->save();
        $this->site->forceFill(['mail_package_id' => $package->id])->save();
        $this->mailcow->addMailbox('info@acme.test', 1000);
    }

    public function test_a_second_create_between_check_and_write_is_turned_away(): void
    {
        $second = null;
        $this->betweenCheckAndWrite(function () use (&$second): void {
            try {
                app(ComailMailboxService::class)->create(
                    new ComailDirectory($this->site, MailcowClient::forComail(), true), 'ikinci', 'acme.test', null, 'uzun-sifre-1', 1, false, false,
                );
            } catch (ComailException $exception) {
                $second = $exception;
            }
        });

        $this->signed('POST', '/mailboxes', $this->site, ['local_part' => 'birinci', 'domain' => 'acme.test', 'password' => 'uzun-sifre-1', 'quota_mb' => 1])->assertCreated();

        $this->assertSame('busy', $second?->error);
        $this->assertSame(409, $second->status);
        $this->assertStringContainsString('tekrar deneyin', $second->getMessage());
        $this->assertSame(['info@acme.test', 'birinci@acme.test'], array_keys($this->mailcow->mailboxes));

        // Released afterwards: now the package itself answers.
        $this->signed('POST', '/mailboxes', $this->site, ['local_part' => 'ikinci', 'domain' => 'acme.test', 'password' => 'uzun-sifre-1'])
            ->assertStatus(422)->assertJsonPath('error', 'limit_mailboxes');
    }

    public function test_every_write_that_counts_against_the_package_waits_for_the_lock(): void
    {
        SiteDomain::factory()->create(['site_id' => $this->site->id, 'domain' => 'ikinci.test']);
        $writes = [
            ['POST', '/mailboxes', ['local_part' => 'yeni', 'domain' => 'acme.test', 'password' => 'uzun-sifre-1', 'quota_mb' => 500]],
            ['PATCH', '/mailboxes/info@acme.test', ['quota_mb' => 2000]],
            ['POST', '/mailboxes/bulk', ['action' => 'quota', 'addresses' => ['info@acme.test'], 'quota_mb' => 2000]],
            ['POST', '/aliases', ['address' => 'satis@acme.test', 'goto' => ['info@acme.test']]],
            ['PUT', '/collector/catch-all', ['domain' => 'acme.test', 'target' => 'info@acme.test', 'enabled' => true]],
        ];
        $lock = Cache::lock(ComailPackageLock::key((string) $this->site->id), 60);
        $this->assertTrue($lock->get());
        $this->mailcow->calls = [];
        foreach ($writes as [$method, $path, $data]) {
            $this->signed($method, $path, $this->site, $data)->assertStatus(409)->assertJsonPath('error', 'busy');
        }
        $this->assertSame([], $this->mailcow->paths());

        // What does not count is not held up.
        $this->signed('PATCH', '/mailboxes/info@acme.test', $this->site, ['name' => 'Bilgi'])->assertOk();
        $this->signed('POST', '/mailboxes/bulk', $this->site, ['action' => 'deactivate', 'addresses' => ['info@acme.test']])->assertOk();
        $lock->release();

        // Freed: each works, one after the other, so none leaves the lock behind or waits for itself.
        foreach (array_slice($writes, 0, 4) as [$method, $path, $data]) {
            $this->assertTrue($this->signed($method, $path, $this->site, $data)->isSuccessful(), $method.' '.$path);
        }
        $this->signed('PUT', '/collector/catch-all', $this->site, $writes[4][2])->assertStatus(422)->assertJsonPath('error', 'limit_alias');
        $this->assertTrue($lock->get());
    }

    public function test_the_lock_is_the_one_of_the_site_that_owns_the_domain(): void
    {
        $sibling = $this->comailSite('kardes.test', ['comail_share_group' => 'grup']);
        $this->comailDomain($sibling, 'kardes.test');
        $sibling->forceFill(['mail_package_id' => $this->site->mail_package_id])->save();
        $this->site->forceFill(['comail_share_group' => 'grup'])->save();

        $this->assertTrue(Cache::lock(ComailPackageLock::key((string) $sibling->id), 60)->get());
        $this->signed('POST', '/mailboxes', $this->site, ['local_part' => 'a', 'domain' => 'kardes.test', 'password' => 'uzun-sifre-1'])
            ->assertStatus(409)->assertJsonPath('error', 'busy');
        $this->signed('POST', '/mailboxes', $this->site, ['local_part' => 'a', 'domain' => 'acme.test', 'password' => 'uzun-sifre-1'])->assertCreated();
    }

    public function test_a_quota_is_checked_against_what_mailcow_holds_now(): void
    {
        $this->mailcow->addMailbox('satis@acme.test', 1000);
        // Another request raises the other box after this one listed the mailboxes.
        $this->betweenCheckAndWrite(static fn () => null, before: function (): void {
            $this->mailcow->mailboxes['satis@acme.test']['quota'] = 1900 * 1048576;
        });
        $this->signed('PATCH', '/mailboxes/info@acme.test', $this->site, ['quota_mb' => 2000])->assertStatus(422)->assertJsonPath('error', 'limit_storage');
    }

    public function test_a_new_domain_waits_for_the_lock(): void
    {
        $this->site->mailPackage->forceFill(['domain_limit' => 2])->save();
        SiteDomain::factory()->create(['site_id' => $this->site->id, 'domain' => 'ikinci.test']);
        $lock = Cache::lock(ComailPackageLock::key((string) $this->site->id), 60);
        $lock->get();
        $this->signed('POST', '/domains', $this->site, ['domain' => 'ikinci.test'])->assertStatus(409)->assertJsonPath('error', 'busy');
        $lock->release();
        $this->signed('POST', '/domains', $this->site, ['domain' => 'ikinci.test'])->assertCreated();
    }

    public function test_domains_are_counted_under_the_lock(): void
    {
        $this->site->mailPackage->forceFill(['domain_limit' => 2])->save();
        foreach (['ikinci.test', 'ucuncu.test'] as $domain) {
            SiteDomain::factory()->create(['site_id' => $this->site->id, 'domain' => $domain]);
        }

        // The other request's domain appears after this one's first check.
        $this->app->instance(ComailLimits::class, new class($this->site) extends ComailLimits
        {
            private bool $done = false;

            public function __construct(private readonly Site $owner) {}

            public function assertCanAddDomain(Site $site): void
            {
                parent::assertCanAddDomain($site);
                if (! $this->done) {
                    $this->done = true;
                    SiteComailDomain::query()->create(['site_id' => $this->owner->id, 'domain' => 'ucuncu.test', 'is_primary' => false, 'status' => 'active']);
                }
            }
        });
        $this->signed('POST', '/domains', $this->site, ['domain' => 'ikinci.test'])->assertStatus(422)->assertJsonPath('error', 'limit_domains');
        $this->assertSame(2, $this->site->comailDomains()->count());
    }

    /**
     * Runs `$other` once, after the package check of a request and before its write; `$before`
     * once, just before the check.
     */
    private function betweenCheckAndWrite(Closure $other, ?Closure $before = null): void
    {
        $this->app->instance(ComailLimits::class, new class($other, $before ?? static fn () => null) extends ComailLimits
        {
            private bool $running = false;

            public function __construct(private readonly Closure $other, private readonly Closure $before) {}

            public function quotaForNewMailbox(ComailDirectory $directory, ?int $requestedMb): int
            {
                $quota = parent::quotaForNewMailbox($directory, $requestedMb);
                if (! $this->running) {
                    $this->running = true;
                    ($this->other)();
                }

                return $quota;
            }

            public function assertQuotaChange(ComailDirectory $directory, array $mailbox, int $newQuotaMb): void
            {
                ($this->before)();
                parent::assertQuotaChange($directory, $mailbox, $newQuotaMb);
            }
        });
    }
}
