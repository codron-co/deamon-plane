<?php

namespace Tests\Feature\Sites;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Enums\WaitingDeployAction;
use App\Jobs\ProcessOpsBackgroundJob;
use App\Models\CoolifyConnection;
use App\Models\Deployment;
use App\Models\McpToken;
use App\Models\OpsBackgroundJob;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\Coolify\DockerImageLabels;
use App\Services\Ops\DeployRequestOutcome;
use App\Services\Ops\WaitingDeployQueue;
use App\Services\Sites\SiteDomainRedirect;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Extra hosts answer with a 301 to the primary (Google Ads "cloaking" suspension of a
 * site served 200 on three domains, 2026-12).
 */
class SiteDomainPrimaryRedirectTest extends TestCase
{
    use RefreshDatabase;

    private const APP = 'redirapp00000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_every_extra_host_redirects_by_default_and_a_new_row_starts_on(): void
    {
        $site = $this->site();

        $this->assertSame(['www.beyaz.test', 'beyaz.com.tr', 'www.beyaz.com.tr'], $site->primaryRedirectHosts());

        $row = $site->domains()->create(['domain' => 'yeni.test', 'is_primary' => false, 'is_temporary' => false]);
        $this->assertTrue($row->redirectsToPrimary());
        $this->assertTrue((bool) $row->fresh()->redirect_to_primary);
        $this->assertContains('yeni.test', $site->fresh()->primaryRedirectHosts());
    }

    public function test_off_temporary_pending_zone_and_waiting_dns_hosts_are_not_redirected(): void
    {
        $site = $this->site();
        $site->domains()->where('domain', 'beyaz.com.tr')->update(['redirect_to_primary' => false]);
        $site->domains()->create(['domain' => 'gecici.sitedemo.tr', 'is_temporary' => true]);
        $site->domains()->create([
            'domain' => 'baska.net',
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_zone_status' => 'pending',
        ]);

        $this->assertSame(['www.beyaz.test', 'www.beyaz.com.tr'], $site->fresh()->primaryRedirectHosts());

        // While the site waits on DNS Coolify only serves the preview: nothing redirects.
        $site->update(['temporary_domain' => 'gecici.sitedemo.tr']);
        $this->assertSame([], $site->fresh()->primaryRedirectHosts());
    }

    public function test_toggle_rewrites_the_labels_redeploys_and_audits(): void
    {
        $site = $this->site(withApp: true);
        $this->fakeImageApp();
        $this->expectRedeploys($site, 1);

        $this->actingAs($this->operator())
            ->patchJson(route('ops.sites.domains.redirect', [$site, $this->row($site, 'beyaz.com.tr')]), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('changed', true)
            ->assertJsonPath('redirect_to_primary', false)
            ->assertJsonPath('effective', false);

        $this->assertFalse((bool) $this->row($site, 'beyaz.com.tr')->redirect_to_primary);

        $hosts = ['beyaz.test', 'www.beyaz.test', 'beyaz.com.tr', 'www.beyaz.com.tr'];
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/applications/'.self::APP)
            && base64_decode((string) ($request->data()['custom_labels'] ?? ''), true)
                === DockerImageLabels::for(self::APP, $hosts, redirectHosts: ['www.beyaz.test', 'www.beyaz.com.tr']));

        $audit = $site->auditLogs()->where('action', 'site.domain_redirect_updated')->sole();
        $this->assertSame(['domain' => 'beyaz.com.tr', 'redirect_to_primary' => true], $audit->before);
        $this->assertSame(['www.beyaz.test', 'www.beyaz.com.tr'], $audit->after['redirect_hosts']);
    }

    public function test_the_same_value_again_is_a_no_op(): void
    {
        $site = $this->site(withApp: true);
        Http::preventStrayRequests();
        Http::fake();
        $this->expectRedeploys($site, 0);

        $this->actingAs($this->operator())
            ->patchJson(route('ops.sites.domains.redirect', [$site, $this->row($site, 'beyaz.com.tr')]), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('changed', false);

        Http::assertNothingSent();
        $this->assertSame(0, $site->auditLogs()->where('action', 'site.domain_redirect_updated')->count());
    }

    public function test_the_primary_cannot_be_redirected_and_viewers_cannot_toggle(): void
    {
        $site = $this->site();

        $this->actingAs($this->operator())
            ->patchJson(route('ops.sites.domains.redirect', [$site, $this->row($site, 'beyaz.test')]), ['enabled' => false])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $viewer = User::factory()->create();
        $viewer->assignRole(OpsRole::Viewer->value);
        $this->actingAs($viewer)
            ->patchJson(route('ops.sites.domains.redirect', [$site, $this->row($site, 'beyaz.com.tr')]), ['enabled' => false])
            ->assertForbidden();

        $this->assertTrue((bool) $this->row($site, 'beyaz.com.tr')->redirect_to_primary);
    }

    public function test_mcp_set_domain_redirect_goes_through_the_panel_route(): void
    {
        $site = $this->site();
        $token = $this->token();

        $result = $this->mcp($token, 'set_domain_redirect', ['site' => 'beyaz', 'domain' => 'beyaz.com.tr', 'enabled' => false]);

        $this->assertFalse($result['isError'] ?? false);
        $this->assertFalse((bool) $this->row($site, 'beyaz.com.tr')->redirect_to_primary);
        $this->assertSame(1, $site->auditLogs()->where('action', 'site.domain_redirect_updated')->count());

        $unknown = $this->mcp($token, 'set_domain_redirect', ['site' => 'beyaz', 'domain' => 'nope.test', 'enabled' => false]);
        $this->assertTrue($unknown['isError']);
    }

    public function test_mcp_list_domain_redirects_reports_setting_effect_and_probe(): void
    {
        $site = $this->site();
        $site->domains()->where('domain', 'www.beyaz.com.tr')->update(['redirect_to_primary' => false]);
        Http::preventStrayRequests();
        Http::fake([
            'https://www.beyaz.test/' => Http::response('', 301, ['Location' => 'https://beyaz.test/']),
            'https://beyaz.com.tr/' => Http::response('<html>', 200),
            'https://www.beyaz.com.tr/' => Http::response('<html>', 200),
        ]);

        $result = $this->mcp($this->token(), 'list_domain_redirects', ['site' => 'beyaz', 'probe' => true]);
        $rows = collect($result['structuredContent']['sites'][0]['domains'])->keyBy('domain');

        $this->assertSame('beyaz.test', $result['structuredContent']['sites'][0]['primary_domain']);
        $this->assertFalse($rows->has('beyaz.test'));
        $this->assertSame('redirect_ok', $rows['www.beyaz.test']['probe']['verdict']);
        $this->assertTrue($rows['beyaz.com.tr']['effective']);
        $this->assertSame('duplicate', $rows['beyaz.com.tr']['probe']['verdict']);
        $this->assertFalse($rows['www.beyaz.com.tr']['redirect_to_primary']);
        $this->assertSame('off', $rows['www.beyaz.com.tr']['note']);

        // Fleet listing without probe never leaves Plane.
        $fleet = $this->mcp($this->token(), 'list_domain_redirects', []);
        $this->assertSame(['beyaz'], array_column($fleet['structuredContent']['sites'], 'site'));
        $this->assertArrayNotHasKey('probe', $fleet['structuredContent']['sites'][0]['domains'][0]);
    }

    public function test_bulk_apply_domain_redirects_queues_a_labels_job_and_the_job_writes_labels_without_deploying(): void
    {
        $site = $this->site(withApp: true);
        Queue::fake();

        $result = $this->mcp($this->token(), 'bulk_sites', ['action' => 'apply_domain_redirects', 'sites' => ['beyaz']]);
        $this->assertFalse($result['isError'] ?? false);
        $job = OpsBackgroundJob::query()->where('type', 'sites.bulk_domain_labels')->sole();
        $this->assertSame([$site->id], $job->payload['site_ids']);
        Queue::assertPushed(ProcessOpsBackgroundJob::class);

        $this->fakeImageApp();
        $this->expectRedeploys($site, 0);
        app(SiteDomainRedirect::class)->applyLabels($site, null, null);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && DockerImageLabels::redirectedHosts((string) base64_decode((string) ($request->data()['custom_labels'] ?? ''), true))
                === ['www.beyaz.test', 'beyaz.com.tr', 'www.beyaz.com.tr']);
        $this->assertSame(1, $site->auditLogs()->where('action', 'site.domain_labels_applied')->count());
    }

    private function site(bool $withApp = false): Site
    {
        $attributes = [
            'slug' => 'beyaz',
            'status' => SiteStatus::Active,
            'primary_domain' => 'beyaz.test',
        ];
        if ($withApp) {
            $connection = CoolifyConnection::factory()->create([
                'base_url' => 'https://coolify.example',
                'api_token' => 'redirect-token',
            ]);
            $attributes += ['coolify_app_uuid' => self::APP, 'coolify_connection_id' => $connection->id];
        }

        $site = Site::factory()->withSecrets()->create($attributes);
        SiteDomain::factory()->primary()->create(['site_id' => $site->id, 'domain' => 'beyaz.test']);
        SiteDomain::factory()->create(['site_id' => $site->id, 'domain' => 'www.beyaz.test', 'is_www' => true]);
        SiteDomain::factory()->create(['site_id' => $site->id, 'domain' => 'beyaz.com.tr']);
        SiteDomain::factory()->create(['site_id' => $site->id, 'domain' => 'www.beyaz.com.tr', 'is_www' => true]);

        return $site->fresh();
    }

    private function row(Site $site, string $host): SiteDomain
    {
        return $site->domains()->where('domain', $host)->sole();
    }

    private function fakeImageApp(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if ($request->method() === 'GET' && str_ends_with($url, '/applications/'.self::APP)) {
                return Http::response(['uuid' => self::APP, 'build_pack' => 'dockerimage', 'status' => 'running:healthy'], 200);
            }
            if (str_contains($url, '/envs')) {
                return Http::response([], 200);
            }
            if ($request->method() === 'PATCH' && str_ends_with($url, '/applications/'.self::APP)) {
                return Http::response(['uuid' => self::APP, 'build_pack' => 'dockerimage'], 200);
            }

            return Http::response(['error' => 'unexpected '.$url], 404);
        });
    }

    private function expectRedeploys(Site $site, int $times): void
    {
        $queue = Mockery::mock(WaitingDeployQueue::class);
        $queue->shouldReceive('request')
            ->times($times)
            ->withArgs(fn (Site $target, WaitingDeployAction $action): bool => $target->is($site) && $action === WaitingDeployAction::Redeploy)
            ->andReturn(DeployRequestOutcome::started(Deployment::factory()->make(['site_id' => $site->id])));
        $this->app->instance(WaitingDeployQueue::class, $queue);
    }

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(OpsRole::Operator->value);

        return $user;
    }

    private function token(): string
    {
        [, $token] = McpToken::issue($this->operator(), 'agent', ['read', 'write']);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function mcp(string $token, string $tool, array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result');
    }
}
