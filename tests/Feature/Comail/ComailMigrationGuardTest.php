<?php

namespace Tests\Feature\Comail;

use App\Models\Site;
use App\Services\Comail\PublicMailHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\TestCase;

/**
 * Where a migration may connect to: our mail server opens the connection, so a customer must not
 * be able to point it at an internal service (docs/security.md).
 */
class ComailMigrationGuardTest extends TestCase
{
    use BillingTestHelpers;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
        $this->site = $this->comailSite();
        $this->comailDomain($this->site);
        $this->starterPackage()->forceFill(['mailbox_limit' => 2])->save();
        $this->site->forceFill(['mail_package_id' => $this->starterPackage()->id])->save();
        $this->mailcow->addMailbox('info@acme.test');
        $this->resolver->set('A', 'imap.old.example', [['ip' => '142.250.102.108']]);
    }

    public function test_only_the_two_imap_ports(): void
    {
        $this->migrate(['port' => 3306])->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertSee('993');
        $this->migrate(['port' => 6379])->assertStatus(422);
        $this->migrate(['port' => 143, 'security' => 'TLS'])->assertCreated();
        $this->migrate(['port' => 993])->assertCreated();
    }

    public function test_an_unresolvable_host_is_refused(): void
    {
        $this->migrate(['host' => 'yok.example'])->assertStatus(422)->assertJsonPath('error', 'host_not_found');
        $this->assertSame([], $this->mailcow->syncjobs);
    }

    #[DataProvider('internalAddresses')]
    public function test_a_host_with_any_address_that_is_not_public_is_refused(string $type, string $ip): void
    {
        $this->resolver->set('A', 'imap.old.example', [['ip' => '142.250.102.108'], ...($type === 'A' ? [['ip' => $ip]] : [])]);
        $this->resolver->set('AAAA', 'imap.old.example', [['ip' => '2a00:1450:4001:82b::1'], ...($type === 'AAAA' ? [['ip' => $ip]] : [])]);

        $this->migrate()->assertStatus(422)->assertJsonPath('error', 'host_not_public');
        $this->assertSame([], $this->mailcow->syncjobs);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function internalAddresses(): array
    {
        $rows = [];
        foreach (['0.0.0.0', '10.0.0.5', '100.64.0.1', '100.127.255.254', '127.0.0.1', '169.254.169.254', '172.16.0.1', '172.31.9.9', '192.168.1.1', '192.0.0.8', '198.18.0.1', '224.0.0.1', '240.0.0.1', '255.255.255.255', 'x', ''] as $ip) {
            $rows['A '.$ip] = ['A', $ip];
        }
        foreach (['::', '::1', '::ffff:10.0.0.5', '::ffff:142.250.102.108', '::10.0.0.5', '64:ff9b::a00:5', '64:ff9b:1::a00:5', 'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1', 'ff02::1', '2001::1', '2001:db8::1', '2002:a00:5::1', '3fff::1', '100::1'] as $ip) {
            $rows['AAAA '.$ip] = ['AAAA', $ip];
        }

        return $rows;
    }

    public function test_public_addresses_and_our_own_public_server_are_fine(): void
    {
        foreach (['142.250.102.108', '31.97.79.49', '72.62.117.147', '100.63.255.255', '100.128.0.1', '172.32.0.1', '2a00:1450:4001:82b::1', '2606:4700::1111', '2001:4860:4860::8888'] as $ip) {
            $this->assertTrue(PublicMailHost::isPublic($ip), $ip);
        }
        $this->resolver->set('A', 'v6.old.example', [])->set('AAAA', 'v6.old.example', [['ip' => '2a00:1450:4001:82b::1']]);
        $this->migrate(['host' => 'v6.old.example'])->assertCreated();
    }

    public function test_active_jobs_are_capped_per_mailbox_and_per_customer(): void
    {
        foreach (range(1, 3) as $i) {
            $this->migrate(['user' => 'u'.$i])->assertCreated();
        }
        $this->migrate(['user' => 'u4'])->assertStatus(422)->assertJsonPath('error', 'limit_migrations')->assertSee('3 ta');

        // A stopped job does not count.
        $first = array_key_first($this->mailcow->syncjobs);
        $this->mailcow->syncjobs[$first]['active'] = 0;
        $this->migrate(['user' => 'u4'])->assertCreated();

        // Two mailboxes in the package: 5 for the customer, jobs of other customers aside.
        $this->mailcow->addMailbox('satis@acme.test');
        $this->mailcow->syncjobs[900] = ['id' => 900, 'user2' => 'ceo@other.test', 'host1' => 'x', 'user1' => 'u', 'active' => 1];
        $this->migrate(['mailbox' => 'satis@acme.test', 'user' => 's1'])->assertCreated();
        $this->migrate(['mailbox' => 'satis@acme.test', 'user' => 's2'])->assertCreated();
        $this->migrate(['mailbox' => 'satis@acme.test', 'user' => 's3'])->assertStatus(422)->assertJsonPath('error', 'limit_migrations')->assertSee('5 ta');

        $this->site->mailPackage->forceFill(['mailbox_limit' => 3])->save();
        $this->migrate(['mailbox' => 'satis@acme.test', 'user' => 's3'])->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function migrate(array $data = []): TestResponse
    {
        return $this->signed('POST', '/migrations', $this->site, $data + [
            'mailbox' => 'info@acme.test', 'host' => 'imap.old.example', 'port' => 993, 'user' => 'u', 'password' => 'p', 'security' => 'SSL',
        ]);
    }
}
