<?php

namespace Tests\Feature\Mcp;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\CloudflareSetting;
use App\Models\McpToken;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Comail\Support\FakeCloudflare;
use Tests\TestCase;

class DemoDnsDeleteTest extends TestCase
{
    use RefreshDatabase;

    private FakeCloudflare $cloudflare;

    private string $token;

    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();

        CloudflareSetting::factory()->create([
            'account_id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4',
            'api_token' => 'cf-test-token',
            'is_enabled' => true,
            'is_default' => true,
        ]);

        $this->cloudflare = new FakeCloudflare;
        Http::fake($this->cloudflare->fake());
        $this->cloudflare->zone('sitedemo.tr');
        $this->cloudflare->zone('codron.co');
        foreach ([
            'apex' => ['A', 'sitedemo.tr', '72.62.117.147'],
            'wildcard' => ['A', '*.sitedemo.tr', '72.62.117.147'],
            'web' => ['A', 'kuafor.sitedemo.tr', '72.62.117.147'],
            'www' => ['CNAME', 'www.kuafor.sitedemo.tr', 'kuafor.sitedemo.tr'],
            'mx' => ['MX', 'kuafor.sitedemo.tr', 'mx1.hostinger.com'],
            'spf' => ['TXT', 'kuafor.sitedemo.tr', 'v=spf1 include:_spf.mail.hostinger.com ~all'],
            'dmarc' => ['TXT', '_dmarc.kuafor.sitedemo.tr', 'v=DMARC1; p=none'],
            'verify' => ['TXT', 'kuafor.sitedemo.tr', 'google-site-verification=abc'],
            'other' => ['MX', 'restoran.sitedemo.tr', 'mx1.hostinger.com'],
            'mtasts' => ['A', 'mta-sts.kuafor.sitedemo.tr', '31.97.79.49'],
            'zonedmarc' => ['TXT', '_dmarc.sitedemo.tr', 'v=DMARC1; p=none'],
        ] as $key => [$type, $name, $content]) {
            $this->ids[$key] = $this->cloudflare->record('sitedemo.tr', $type, $name, $content);
        }

        $user = User::factory()->create();
        $user->assignRole(OpsRole::Operator->value);
        [, $this->token] = McpToken::issue($user, 'agent', ['read', 'write']);
    }

    public function test_only_demo_and_test_zones_are_allowed(): void
    {
        $result = $this->tool(['zone' => 'codron.co', 'types' => ['MX']]);

        $this->assertTrue($result['isError']);
        $this->assertSame('forbidden', $result['structuredContent']['code']);
        $this->assertSame([], $this->cloudflare->writesOf('DELETE'));
    }

    public function test_a_selection_is_required(): void
    {
        $result = $this->tool(['zone' => 'sitedemo.tr']);

        $this->assertSame('validation_error', $result['structuredContent']['code']);
    }

    public function test_preview_lists_what_would_go_and_what_is_protected_without_deleting(): void
    {
        $preview = $this->tool(['zone' => 'sitedemo.tr', 'name_contains' => 'kuafor'])['structuredContent'];

        $this->assertTrue($preview['preview']);
        $this->assertEqualsCanonicalizing(
            [$this->ids['mx'], $this->ids['spf'], $this->ids['dmarc'], $this->ids['mtasts']],
            array_column($preview['would_delete'], 'id'),
        );
        $this->assertSame(4, $preview['count']);
        $this->assertEqualsCanonicalizing(
            ['web address record', 'www host', 'verification TXT'],
            array_column($preview['protected'], 'reason'),
        );
        $this->assertNotEmpty($preview['preview_token']);
        $this->assertSame([], $this->cloudflare->writesOf('DELETE'));
    }

    public function test_confirm_needs_the_preview_token(): void
    {
        $result = $this->tool(['zone' => 'sitedemo.tr', 'name_contains' => 'kuafor', 'confirmed' => true, 'preview_token' => 'wrong']);

        $this->assertSame('preview_mismatch', $result['structuredContent']['code']);
        $this->assertSame([], $this->cloudflare->writesOf('DELETE'));
    }

    public function test_confirmed_delete_removes_exactly_the_previewed_records_and_audits_each(): void
    {
        $selection = ['zone' => 'sitedemo.tr', 'name_contains' => 'kuafor', 'types' => ['MX', 'TXT']];
        $token = $this->tool($selection)['structuredContent']['preview_token'];

        $result = $this->tool($selection + ['confirmed' => true, 'preview_token' => $token])['structuredContent'];

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['deleted_count']);
        $this->assertArrayNotHasKey($this->ids['mx'], $this->cloudflare->records);
        $this->assertArrayNotHasKey($this->ids['dmarc'], $this->cloudflare->records);
        foreach (['apex', 'wildcard', 'web', 'www', 'verify', 'other'] as $kept) {
            $this->assertArrayHasKey($this->ids[$kept], $this->cloudflare->records, $kept);
        }
        $this->assertSame(3, AuditLog::query()->where('action', 'cloudflare.dns_deleted')->count());
    }

    public function test_protected_ids_are_never_deleted_even_when_named(): void
    {
        $selection = ['zone' => 'sitedemo.tr', 'record_ids' => [$this->ids['apex'], $this->ids['other']]];
        $preview = $this->tool($selection)['structuredContent'];
        $this->assertSame([$this->ids['other']], array_column($preview['would_delete'], 'id'));

        $this->tool($selection + ['confirmed' => true, 'preview_token' => $preview['preview_token']]);

        $this->assertArrayHasKey($this->ids['apex'], $this->cloudflare->records);
        $this->assertArrayNotHasKey($this->ids['other'], $this->cloudflare->records);
    }

    public function test_mta_sts_hosts_may_go_but_the_zone_dmarc_stays(): void
    {
        $preview = $this->tool(['zone' => 'sitedemo.tr', 'record_ids' => [$this->ids['mtasts'], $this->ids['zonedmarc']]])['structuredContent'];

        $this->assertSame([$this->ids['mtasts']], array_column($preview['would_delete'], 'id'));
        $this->assertSame(['zone DMARC policy'], array_column($preview['protected'], 'reason'));
    }

    public function test_unknown_record_ids_are_refused(): void
    {
        $result = $this->tool(['zone' => 'sitedemo.tr', 'record_ids' => ['r999']]);

        $this->assertSame('not_found', $result['structuredContent']['code']);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structuredContent: array<string, mixed>}
     */
    private function tool(array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'delete_demo_dns_records', 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$this->token])->assertOk()->json('result');
    }
}
