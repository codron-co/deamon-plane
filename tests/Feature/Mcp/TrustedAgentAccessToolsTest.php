<?php

namespace Tests\Feature\Mcp;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\DispatchTrustedIpsPushJob;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\TrustedAgentIpSetting;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\TrustedIps\TrustedAgentIpList;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * MCP: trusted agent IP list (get/set/sync_trusted_agent_ips) and agent passes
 * (issue/list/revoke_agent_pass).
 */
class TrustedAgentAccessToolsTest extends TestCase
{
    use RefreshDatabase;

    private const PASS_URL = 'https://shop.example.test/internal/control/v1/agent-pass';

    private const SECRET_LINK = 'https://shop.example.test/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef';

    /** @var array<string, mixed>|null */
    private ?array $fakePass = null;

    /** @var list<array<string, mixed>> */
    private array $fakePasses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
    }

    public function test_tools_follow_token_abilities(): void
    {
        $user = $this->user(OpsRole::SuperAdmin);
        $names = fn (array $abilities): array => collect(
            $this->rpcCall('tools/list', [], McpToken::issue($user, 'agent', $abilities)[1])->json('result.tools'),
        )->pluck('name')->all();

        $read = $names(['read']);
        $this->assertContains('get_trusted_agent_ips', $read);
        $this->assertContains('list_agent_passes', $read);
        $this->assertNotContains('set_trusted_agent_ips', $read);
        $this->assertNotContains('issue_agent_pass', $read);

        $write = $names(['read', 'write']);
        foreach (['sync_trusted_agent_ips', 'issue_agent_pass', 'revoke_agent_pass'] as $tool) {
            $this->assertContains($tool, $write);
        }
        $this->assertNotContains('set_trusted_agent_ips', $write);

        $this->assertContains('set_trusted_agent_ips', $names(['read', 'write', 'danger']));
    }

    public function test_set_trusted_ips_needs_a_danger_token_even_for_a_super_admin(): void
    {
        Queue::fake();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);

        $result = $this->tool('set_trusted_agent_ips', ['ips' => ['212.154.90.79']], $plain);

        $this->assertTrue($result['isError']);
        $this->assertSame('token_ability', $result['structuredContent']['code']);
        $this->assertFalse(TrustedAgentIpSetting::current()->exists);
        Queue::assertNothingPushed();
    }

    public function test_get_trusted_ips_needs_an_operator(): void
    {
        [, $viewer] = McpToken::issue($this->user(OpsRole::Viewer), 'agent', ['read']);
        $this->assertSame('forbidden', $this->tool('get_trusted_agent_ips', [], $viewer)['structuredContent']['code']);

        [, $operator] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read']);
        $this->assertFalse($this->tool('get_trusted_agent_ips', [], $operator)['isError']);
    }

    public function test_set_and_get_trusted_ips_as_super_admin_with_audit(): void
    {
        Queue::fake();
        $user = $this->user(OpsRole::SuperAdmin);
        [, $plain] = McpToken::issue($user, 'agent', ['read', 'write', 'danger']);

        $empty = $this->tool('get_trusted_agent_ips', [], $plain);
        $this->assertFalse($empty['isError']);
        $this->assertFalse($empty['structuredContent']['configured']);

        $set = $this->tool('set_trusted_agent_ips', ['ips' => [
            ['ip' => '212.154.90.79', 'label' => 'Ofis'],
            '72.62.117.147',
            '72.62.117.147',
        ]], $plain);

        $this->assertFalse($set['isError'], json_encode($set));
        $this->assertSame(2, $set['structuredContent']['count']);
        Queue::assertPushed(DispatchTrustedIpsPushJob::class);

        $audit = AuditLog::query()->where('action', 'trusted_ips.updated')->sole();
        $this->assertSame($user->id, $audit->actor_user_id);

        $get = $this->tool('get_trusted_agent_ips', [], McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read'])[1]);
        $this->assertFalse($get['isError']);
        $this->assertTrue($get['structuredContent']['configured']);
        $this->assertSame([['ip' => '212.154.90.79', 'label' => 'Ofis'], ['ip' => '72.62.117.147', 'label' => null]], $get['structuredContent']['entries']);
        $this->assertArrayHasKey('in_sync', $get['structuredContent']['sites']['counts']);
    }

    public function test_set_trusted_ips_validates_and_refuses_operators(): void
    {
        Queue::fake();

        [, $admin] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write', 'danger']);
        $bad = $this->tool('set_trusted_agent_ips', ['ips' => ['192.168.1.0/24']], $admin);
        $this->assertTrue($bad['isError']);
        $this->assertSame('validation_error', $bad['structuredContent']['code']);

        [, $operator] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write', 'danger']);
        $refused = $this->tool('set_trusted_agent_ips', ['ips' => ['212.154.90.79']], $operator);
        $this->assertTrue($refused['isError']);
        $this->assertSame('forbidden', $refused['structuredContent']['code']);

        $this->assertFalse(TrustedAgentIpSetting::current()->exists);
        Queue::assertNothingPushed();
    }

    public function test_set_with_an_empty_list_clears_it(): void
    {
        Queue::fake();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write', 'danger']);

        $result = $this->tool('set_trusted_agent_ips', ['ips' => []], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertTrue(TrustedAgentIpSetting::current()->exists);
        $this->assertSame([], TrustedAgentIpSetting::current()->ips());
    }

    public function test_sync_one_site_pushes_now_by_domain(): void
    {
        $setting = TrustedAgentIpSetting::current();
        $setting->replaceEntries([['ip' => '212.154.90.79', 'label' => null]]);
        $setting->save();
        $site = $this->site();

        Http::fake(['https://shop.example.test/internal/control/v1/trusted-ips' => Http::response([
            'ok' => true, 'trusted_ips' => ['ips' => ['212.154.90.79'], 'source' => 'plane', 'updated_at' => null, 'env_ips' => []],
        ])]);

        [, $plain] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write']);
        $result = $this->tool('sync_trusted_agent_ips', ['site' => 'shop.example.test'], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame('in_sync', $result['structuredContent']['site_state']['state']);
        $this->assertSame(TrustedAgentIpList::hash(['212.154.90.79']), $site->fresh()->getAttribute('trusted_ips_pushed_hash'));
        $this->assertTrue(AuditLog::query()->where('action', 'trusted_ips.push_site')->exists());
    }

    public function test_issue_agent_pass_returns_the_url_but_never_stores_or_logs_it(): void
    {
        Log::spy();
        $site = $this->site();
        $secret = (string) $site->agent_secret_encrypted;
        $user = $this->user(OpsRole::SuperAdmin);
        // The operator's agents use a read+write token: issuing must work without `danger`.
        [, $plain] = McpToken::issue($user, 'agent', ['read', 'write']);

        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'link_expires_at' => '2026-12-11T12:10:00+00:00', 'expires_at' => '2026-12-11T14:00:00+00:00', 'id' => 'ap_01']);

        $result = $this->tool('issue_agent_pass', ['site' => $site->slug, 'ttl_minutes' => 120, 'label' => 'Claude laptop'], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame(self::SECRET_LINK, $result['structuredContent']['pass']['url']);
        $this->assertSame('ap_01', $result['structuredContent']['pass']['id']);

        Http::assertSent(function (Request $request) use ($secret): bool {
            $timestamp = (string) ($request->header(ControlPlaneAgentContract::HEADER_TIMESTAMP)[0] ?? '');
            $nonce = (string) ($request->header(ControlPlaneAgentContract::HEADER_NONCE)[0] ?? '');
            $signature = (string) ($request->header(ControlPlaneAgentContract::HEADER_SIGNATURE)[0] ?? '');

            return $request->url() === self::PASS_URL
                && $request->method() === 'POST'
                && $request->body() === '{"ttl_minutes":120,"label":"Claude laptop"}'
                && ControlPlaneAgentSignature::matches($secret, $timestamp, $nonce, $request->body(), $signature);
        });

        $requested = AuditLog::query()->where('action', 'site.agent_pass.requested')->sole();
        $this->assertSame(['site' => $site->slug, 'ttl_minutes' => 120, 'label' => 'Claude laptop'], $requested->after);

        $audit = AuditLog::query()->where('action', 'site.agent_pass.issued')->sole();
        $this->assertSame($user->id, $audit->actor_user_id);
        $this->assertSame(['site' => $site->slug, 'ttl_minutes' => 120, 'label' => 'Claude laptop', 'pass_id' => 'ap_01', 'expires_at' => '2026-12-11T14:00:00+00:00'], $audit->after);

        // The one-time token appears in no table and no log line.
        foreach (DB::connection()->getSchemaBuilder()->getTableListing() as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString('s3cr3t-0ne-time-t0ken', (string) json_encode($row), "token stored in {$table}");
            }
        }
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($message, $context = []): bool => str_contains((string) json_encode([$message, $context]), 's3cr3t'))]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($message, $context = []): bool => str_contains((string) json_encode([$message, $context]), 's3cr3t'))]);
    }

    public function test_issue_agent_pass_defaults_and_validates_ttl(): void
    {
        $site = $this->site();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);
        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'id' => 'ap_02']);

        $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->body() === '{"ttl_minutes":480,"label":null}');

        $bad = $this->tool('issue_agent_pass', ['site' => $site->slug, 'ttl_minutes' => 1000], $plain);
        $this->assertTrue($bad['isError']);
        $this->assertSame('validation_error', $bad['structuredContent']['code']);
    }

    public function test_agent_pass_on_an_older_cms_is_cms_too_old_without_a_call(): void
    {
        $site = $this->site(['last_health_payload' => ['deamon_version' => '1.2.100']]);
        Http::fake();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);

        $result = $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('cms_too_old', json_encode($result));
        Http::assertNothingSent();
        $this->assertFalse(AuditLog::query()->where('action', 'site.agent_pass.issued')->exists());
    }

    public function test_list_agent_passes_passes_on_only_whitelisted_fields(): void
    {
        $site = $this->site();
        Http::fake([self::PASS_URL => Http::response(['ok' => true, 'passes' => [[
            'id' => 'ap_01', 'label' => 'Claude', 'created_at' => '2026-12-11T10:00:00Z', 'expires_at' => '2026-12-11T18:00:00Z',
            'used_at' => '2026-12-11T10:01:00Z', 'last_seen_at' => null, 'url' => self::SECRET_LINK,
        ]]])]);

        [, $viewer] = McpToken::issue($this->user(OpsRole::Viewer), 'agent', ['read']);
        $this->assertSame('forbidden', $this->tool('list_agent_passes', ['site' => $site->slug], $viewer)['structuredContent']['code']);

        [, $plain] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read']);
        $result = $this->tool('list_agent_passes', ['site' => $site->slug], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame('ap_01', $result['structuredContent']['passes'][0]['id']);
        $this->assertStringNotContainsString('s3cr3t', json_encode($result));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === self::PASS_URL);
    }

    public function test_revoke_agent_pass_by_id_or_all_with_audit(): void
    {
        $site = $this->site();
        Http::fake([self::PASS_URL.'/revoke' => Http::response(['ok' => true, 'revoked' => 1])]);
        [, $plain] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write']);

        $one = $this->tool('revoke_agent_pass', ['site' => $site->slug, 'id' => 'ap_01'], $plain);
        $this->assertFalse($one['isError'], json_encode($one));
        $all = $this->tool('revoke_agent_pass', ['site' => $site->slug, 'all' => true], $plain);
        $this->assertFalse($all['isError']);

        Http::assertSent(fn (Request $request): bool => $request->body() === '{"id":"ap_01"}');
        Http::assertSent(fn (Request $request): bool => $request->body() === '{"all":true}');
        $this->assertSame(2, AuditLog::query()->where('action', 'site.agent_pass.revoked')->count());

        $neither = $this->tool('revoke_agent_pass', ['site' => $site->slug], $plain);
        $this->assertTrue($neither['isError']);
    }

    public function test_only_a_super_admin_issues_but_an_operator_still_revokes(): void
    {
        $site = $this->site();
        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'id' => 'ap_03']);
        [, $operator] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write', 'danger']);

        $this->assertSame('forbidden', $this->tool('issue_agent_pass', ['site' => $site->slug], $operator)['structuredContent']['code']);
        Http::assertNothingSent();

        $this->assertFalse($this->tool('revoke_agent_pass', ['site' => $site->slug, 'id' => 'ap_03'], $operator)['isError']);
    }

    public function test_issue_is_refused_when_the_site_has_five_active_passes(): void
    {
        $site = $this->site();
        $active = array_map(fn (int $i): array => ['id' => 'ap_'.$i, 'expires_at' => now()->addHour()->toIso8601String()], range(1, 5));
        $expired = [['id' => 'ap_old', 'expires_at' => now()->subHour()->toIso8601String()]];
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);

        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'id' => 'ap_6'], [...$active, ...$expired]);
        $result = $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);

        $this->assertTrue($result['isError']);
        $this->assertSame('too_many_active_passes', $result['structuredContent']['error']);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'site.agent_pass.%')->exists());

        // Four active plus expired ones: allowed.
        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'id' => 'ap_6'], [...array_slice($active, 0, 4), ...$expired]);
        $this->assertFalse($this->tool('issue_agent_pass', ['site' => $site->slug], $plain)['isError']);
    }

    public function test_a_pass_url_outside_the_site_domains_is_revoked_and_never_returned(): void
    {
        $site = $this->site();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);

        foreach ([
            'https://evil.example.net/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef',
            'http://shop.example.test/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef',
            'https://user:pw@shop.example.test/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef',
            'https://shop.example.test.evil.net/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef',
        ] as $url) {
            $this->fakePassEndpoints(['url' => $url, 'id' => 'ap_bad']);

            $result = $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);

            $this->assertTrue($result['isError'], $url);
            $this->assertSame('invalid_pass_url', $result['structuredContent']['error'], $url);
            $this->assertStringNotContainsString('s3cr3t', json_encode($result), $url);
            Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/agent-pass/revoke') && $request->body() === '{"id":"ap_bad"}');
        }

        $this->assertFalse(AuditLog::query()->where('action', 'site.agent_pass.issued')->exists());
    }

    public function test_a_pass_url_on_an_attached_domain_is_accepted_case_insensitively(): void
    {
        $site = $this->site();
        SiteDomain::query()->create(['site_id' => $site->id, 'domain' => 'www.shop-alias.example.test', 'is_primary' => false, 'is_www' => true, 'is_temporary' => false]);
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);

        $this->fakePassEndpoints(['url' => 'https://WWW.Shop-Alias.example.test/_agent-pass/s3cr3t-0ne-time-t0ken-abcdef', 'id' => 'ap_alias']);
        $result = $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/revoke'));
    }

    public function test_a_pass_is_revoked_when_its_audit_row_cannot_be_written(): void
    {
        $site = $this->site();
        [, $plain] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write']);
        $this->fakePassEndpoints(['url' => self::SECRET_LINK, 'id' => 'ap_noaudit']);

        AuditLog::creating(function (AuditLog $log): void {
            if ($log->action === 'site.agent_pass.issued') {
                throw new \RuntimeException('audit store down');
            }
        });

        $result = $this->tool('issue_agent_pass', ['site' => $site->slug], $plain);

        $this->assertTrue($result['isError']);
        $this->assertSame('audit_failed', $result['structuredContent']['error']);
        $this->assertStringNotContainsString('s3cr3t', json_encode($result));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/agent-pass/revoke') && $request->body() === '{"id":"ap_noaudit"}');
        $this->assertTrue(AuditLog::query()->where('action', 'site.agent_pass.requested')->exists());
    }

    public function test_viewer_cannot_issue_or_revoke(): void
    {
        $site = $this->site();
        Http::fake();
        [, $plain] = McpToken::issue($this->user(OpsRole::Viewer), 'agent', ['read', 'write']);

        $this->assertSame('forbidden', $this->tool('issue_agent_pass', ['site' => $site->slug], $plain)['structuredContent']['code']);
        $this->assertSame('forbidden', $this->tool('revoke_agent_pass', ['site' => $site->slug, 'all' => true], $plain)['structuredContent']['code']);
        Http::assertNothingSent();
    }

    /**
     * GET agent-pass answers $passes, POST issues $pass, POST /revoke answers ok.
     *
     * @param  array<string, mixed>  $pass
     * @param  list<array<string, mixed>>  $passes
     */
    private function fakePassEndpoints(array $pass, array $passes = []): void
    {
        // Http::fake stubs stack and the first match wins: register once, swap the answers.
        $first = $this->fakePass === null;
        $this->fakePass = $pass;
        $this->fakePasses = $passes;
        if (! $first) {
            return;
        }

        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/agent-pass/revoke')) {
                return Http::response(['ok' => true, 'revoked' => 1]);
            }

            return $request->method() === 'GET'
                ? Http::response(['ok' => true, 'passes' => $this->fakePasses])
                : Http::response(['ok' => true, 'pass' => $this->fakePass]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function site(array $attributes = []): Site
    {
        return Site::factory()->withSecrets()->create(array_merge([
            'slug' => 'shop',
            'status' => SiteStatus::Active,
            'primary_domain' => 'shop.example.test',
            'agent_base_url' => 'https://shop.example.test',
            'last_health_payload' => ['deamon_version' => '1.2.130', 'trusted_ips' => ['count' => 0], 'agent_pass' => []],
        ], $attributes));
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function rpcCall(string $method, array $params, string $token): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass : $params,
        ], ['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structuredContent: array<string, mixed>}
     */
    private function tool(string $name, array $arguments, string $token): array
    {
        return $this->rpcCall('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass : $arguments], $token)->assertOk()->json('result');
    }
}
