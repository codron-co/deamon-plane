<?php

namespace Tests\Feature\Scraper;

use App\Enums\Channel;
use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\ScraperCreditPack;
use App\Models\ScraperWallet;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ScraperOpsTest extends TestCase
{
    use RefreshDatabase;

    private const SHARED_SECRET = 'test-scraper-shared-secret';

    private const WORKER = 'https://scraper.example.test';

    private const PUSH_URL = 'https://shop.example.test/internal/control/v1/scraping';

    private const MODULES_URL = 'https://shop.example.test/internal/control/v1/modules';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        config([
            'scraper.shared_secret' => self::SHARED_SECRET,
            'scraper.worker_url' => self::WORKER,
        ]);
    }

    public function test_detail_page_shows_the_scraping_card_without_creating_a_wallet(): void
    {
        $site = $this->site();

        $this->actingAs($this->user(OpsRole::SuperAdmin))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('id="site-scraper"', false)
            ->assertSee('data-scraper-package="free"', false)
            ->assertSee(route('ops.sites.scraper.package', $site), false)
            ->assertSee(route('ops.sites.scraper.push', $site), false)
            ->assertDontSee($this->token());

        $this->assertSame(0, ScraperWallet::query()->count());
    }

    public function test_viewer_sees_the_card_read_only_and_cannot_write(): void
    {
        $site = $this->site();
        $viewer = $this->user(OpsRole::Viewer);

        $this->actingAs($viewer)
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('Paket ve kredi değiştirmek için Super Admin yetkisi gerekir.')
            ->assertDontSee(route('ops.sites.scraper.package', $site), false);

        $this->actingAs($viewer)->postJson(route('ops.sites.scraper.package', $site), ['package' => 'pro'])->assertForbidden();
        $this->actingAs($viewer)->postJson(route('ops.sites.scraper.credits', $site), ['kind' => 'pack', 'reason' => 'test'])->assertForbidden();
        $this->actingAs($viewer)->postJson(route('ops.sites.scraper.push', $site))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_operator_views_and_pushes_but_cannot_change_package_or_credits(): void
    {
        $site = $this->site();
        $operator = $this->user(OpsRole::Operator);

        $this->actingAs($operator)
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('id="site-scraper"', false)
            ->assertSee(route('ops.sites.scraper.push', $site), false)
            ->assertDontSee(route('ops.sites.scraper.package', $site), false)
            ->assertDontSee(route('ops.sites.scraper.credits', $site), false)
            ->assertSee('Paket ve kredi değiştirmek için Super Admin yetkisi gerekir.');

        $this->actingAs($operator)->getJson(route('ops.sites.scraper.show', $site))->assertOk();
        $this->actingAs($operator)->postJson(route('ops.sites.scraper.package', $site), ['package' => 'pro'])->assertForbidden();
        foreach (['pack', 'grant', 'deduct'] as $kind) {
            $this->actingAs($operator)
                ->postJson(route('ops.sites.scraper.credits', $site), ['kind' => $kind, 'credits' => 100, 'reason' => 'test'])
                ->assertForbidden();
        }

        $this->assertSame('free', ScraperWallet::query()->firstOrFail()->package);
        $this->assertSame(0, ScraperCreditPack::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'scraper.%')->count());
    }

    public function test_super_admin_sets_the_package_and_it_is_audited(): void
    {
        $site = $this->site();
        $user = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($user)
            ->postJson(route('ops.sites.scraper.package', $site), ['package' => 'growth', 'reason' => 'Fatura 2026-120'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('wallet.package', 'growth')
            ->assertJsonPath('wallet.package_credits_left', 30000)
            ->assertJsonPath('wallet.credits_left', 30100);

        $audit = AuditLog::query()->where('action', 'scraper.package_changed')->firstOrFail();
        $this->assertSame($user->id, $audit->actor_user_id);
        $this->assertSame('free', $audit->before['package']);
        $this->assertSame('growth', $audit->after['package']);

        $this->actingAs($user)
            ->postJson(route('ops.sites.scraper.package', $site), ['package' => 'gold'])
            ->assertStatus(422);
    }

    public function test_add_on_pack_needs_a_reason_and_defaults_to_5000_for_90_days(): void
    {
        $site = $this->site();
        $user = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($user)
            ->postJson(route('ops.sites.scraper.credits', $site), ['kind' => 'pack'])
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson(route('ops.sites.scraper.credits', $site), ['kind' => 'pack', 'reason' => 'EFT 11.12'])
            ->assertOk()
            ->assertJsonPath('wallet.pack_credits_left', 5000);

        $pack = ScraperCreditPack::query()->firstOrFail();
        $this->assertSame('purchase', $pack->source);
        $this->assertSame(90, (int) round(now()->diffInDays($pack->expires_at)));
        $this->assertSame(1, AuditLog::query()->where('action', 'scraper.pack_added')->count());

        $this->actingAs($user)
            ->postJson(route('ops.sites.scraper.credits', $site), ['kind' => 'deduct', 'credits' => 200, 'reason' => 'Hatalı tanım'])
            ->assertOk()
            ->assertJsonPath('wallet.credits_left', 100 + 5000 - 200);
    }

    public function test_push_sends_the_hmac_site_token_over_the_signed_agent_and_never_records_it(): void
    {
        $site = $this->site();
        Log::spy();
        Http::fake([self::PUSH_URL => Http::response(['ok' => true, 'enabled' => true, 'worker_url' => self::WORKER, 'has_token' => true], 200)]);

        $response = $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.scraper.push', $site))
            ->assertOk()
            ->assertJsonPath('wallet.settings_push.state', 'ok');

        $this->assertStringNotContainsString($this->token(), (string) $response->getContent());

        Http::assertSent(function (Request $request) use ($site): bool {
            $body = json_decode($request->body(), true);

            return $request->url() === self::PUSH_URL
                && $body === ['enabled' => true, 'worker_url' => self::WORKER, 'site_slug' => $site->slug, 'site_token' => $this->token()]
                && $this->signatureMatches($request, $site);
        });

        $audit = AuditLog::query()->where('action', 'scraper.settings_pushed')->firstOrFail();
        $this->assertStringNotContainsString($this->token(), json_encode($audit->after, JSON_THROW_ON_ERROR));
        Log::shouldNotHaveReceived('warning');
    }

    public function test_push_failure_is_reported_and_a_token_echo_is_rejected(): void
    {
        $site = $this->site();
        Http::fake([self::PUSH_URL => Http::response(['ok' => true, 'site_token' => $this->token()], 200)]);

        $response = $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.scraper.push', $site))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertStringNotContainsString($this->token(), (string) $response->getContent());
        $this->assertSame('secret_echoed', ScraperWallet::query()->firstOrFail()->settings_push_error);
    }

    public function test_push_without_configuration_never_calls_the_site(): void
    {
        config(['scraper.shared_secret' => '']);
        $site = $this->site();

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.scraper.push', $site))
            ->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame('not_configured', ScraperWallet::query()->firstOrFail()->settings_push_error);
    }

    public function test_turning_the_scraping_module_on_pushes_the_settings(): void
    {
        $site = $this->site();
        Http::fake([
            self::MODULES_URL => Http::sequence()
                ->push(['ok' => true, 'modules' => [
                    ['slug' => 'scraping', 'name' => 'İşletme Tarama', 'tagline' => '', 'category' => 'marketing', 'installed' => false, 'enabled' => false, 'locked' => false, 'requires' => []],
                ]], 200)
                ->push(['ok' => true, 'module' => 'scraping', 'enabled' => true, 'changed' => ['scraping']], 200),
            self::PUSH_URL => Http::response(['ok' => true], 200),
        ]);

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.modules.update', $site), ['module' => 'scraping', 'enabled' => true])
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUSH_URL
            && json_decode($request->body(), true)['site_token'] === $this->token());
        $this->assertSame('ok', ScraperWallet::query()->firstOrFail()->pushState());
    }

    public function test_mcp_package_and_grant_tools_are_refused_for_an_operator(): void
    {
        $this->site();
        [, $plain] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write']);

        $this->assertFalse($this->tool('get_scraper_wallet', ['site' => 'shop'], $plain)['isError']);
        $this->assertTrue($this->tool('set_scraper_package', ['site' => 'shop', 'package' => 'pro'], $plain)['isError']);
        $this->assertTrue($this->tool('grant_scraper_credits', ['site' => 'shop', 'kind' => 'grant', 'credits' => 500, 'reason' => 'Deneme'], $plain)['isError']);

        $this->assertSame('free', ScraperWallet::query()->firstOrFail()->package);
        $this->assertSame(0, ScraperCreditPack::query()->count());
    }

    public function test_mcp_wallet_package_and_grant_tools(): void
    {
        $site = $this->site();
        $user = $this->user(OpsRole::SuperAdmin);
        [, $plain] = McpToken::issue($user, 'agent', ['read', 'write']);

        $wallet = $this->tool('get_scraper_wallet', ['site' => 'shop'], $plain);
        $this->assertFalse($wallet['isError']);
        $this->assertSame(100, $wallet['structuredContent']['wallet']['credits_left']);
        $this->assertStringNotContainsString($this->token(), json_encode($wallet, JSON_THROW_ON_ERROR));

        $set = $this->tool('set_scraper_package', ['site' => 'shop', 'package' => 'starter'], $plain);
        $this->assertFalse($set['isError']);
        $this->assertSame('starter', ScraperWallet::query()->firstOrFail()->package);

        $missingReason = $this->tool('grant_scraper_credits', ['site' => 'shop', 'kind' => 'grant', 'credits' => 500], $plain);
        $this->assertTrue($missingReason['isError']);

        $grant = $this->tool('grant_scraper_credits', ['site' => 'shop', 'kind' => 'grant', 'credits' => 500, 'reason' => 'Deneme hediyesi'], $plain);
        $this->assertFalse($grant['isError']);
        $this->assertSame('grant', ScraperCreditPack::query()->firstOrFail()->source);

        $this->assertSame(2, AuditLog::query()->whereIn('action', ['scraper.package_changed', 'scraper.credits_granted'])->where('actor_user_id', $user->id)->count());
    }

    public function test_mcp_tool_abilities(): void
    {
        $user = $this->user(OpsRole::Operator);
        $names = fn (array $abilities): array => collect(
            $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new \stdClass], [
                'Authorization' => 'Bearer '.McpToken::issue($user, 'agent', $abilities)[1],
            ])->assertOk()->json('result.tools'),
        )->pluck('name')->all();

        $read = $names(['read']);
        $this->assertContains('get_scraper_wallet', $read);
        $this->assertNotContains('set_scraper_package', $read);

        $write = $names(['read', 'write']);
        foreach (['set_scraper_package', 'grant_scraper_credits', 'push_scraper_settings'] as $tool) {
            $this->assertContains($tool, $write);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments, string $token): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result');
    }

    private function token(): string
    {
        return hash_hmac('sha256', 'shop', self::SHARED_SECRET);
    }

    private function signatureMatches(Request $request, Site $site): bool
    {
        $header = static function (string $name) use ($request): string {
            $value = $request->header($name);

            return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
        };

        return $header(ControlPlaneAgentContract::HEADER_SIGNATURE) === ControlPlaneAgentSignature::sign(
            (string) $site->agent_secret_encrypted,
            $header(ControlPlaneAgentContract::HEADER_TIMESTAMP),
            $header(ControlPlaneAgentContract::HEADER_NONCE),
            $request->body(),
        );
    }

    private function site(): Site
    {
        return Site::factory()->create([
            'name' => 'Shop',
            'slug' => 'shop',
            'primary_domain' => 'shop.example.test',
            'channel' => Channel::Main,
            'status' => SiteStatus::Active,
            'agent_base_url' => 'https://shop.example.test',
            'agent_secret_encrypted' => 'plane-scraper-agent-secret',
        ]);
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create(['locale' => 'tr']);
        $user->assignRole($role->value);

        return $user;
    }
}
