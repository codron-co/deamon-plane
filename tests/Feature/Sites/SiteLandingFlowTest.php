<?php

namespace Tests\Feature\Sites;

use App\Enums\Channel;
use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Models\CloudflareSetting;
use App\Models\CoolifySetting;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteLandingFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CF_TOKEN = 'cf-landing-secret-token';

    private const ACCOUNT_ID = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        $this->fakeSharedPlacement();

        CoolifySetting::factory()->create([
            'base_url' => 'https://coolify.test',
            'api_token' => 'test-coolify-token',
            'default_project_uuid' => 'proj_test',
            'default_server_uuid' => 'srv_test',
        ]);
    }

    public function test_create_persists_www_and_extra_alias_on_the_same_apex(): void
    {
        $this->seedCloudflare();

        $this->actingAs($this->user(OpsRole::Operator))
            ->post(route('ops.sites.store'), [
                'site_package_id' => 'kurumsal',
                'slug' => 'izyem',
                'name' => 'Izyem',
                'domain' => 'izyem.test',
                'aliases' => ['shop.izyem.test'],
                'channel' => 'beta',
            ])
            ->assertRedirect();

        $site = Site::query()->where('slug', 'izyem')->first();
        $this->assertNotNull($site);
        $this->assertSame('izyem.test', $site->primary_domain);
        $this->assertTrue($site->domains()->where('domain', 'izyem.test')->where('is_primary', true)->exists());
        $this->assertTrue($site->domains()->where('domain', 'www.izyem.test')->where('is_www', true)->exists());
        $this->assertTrue($site->domains()->where('domain', 'shop.izyem.test')->exists());
        $this->assertTrue($site->domains()->where('domain', 'www.shop.izyem.test')->where('is_www', true)->exists());
    }

    public function test_create_accepts_alias_on_a_different_apex(): void
    {
        $this->actingAs($this->user(OpsRole::Operator))
            ->post(route('ops.sites.store'), [
                'site_package_id' => 'kurumsal',
                'slug' => 'izyem',
                'name' => 'Izyem',
                'domain' => 'izyem.test',
                'aliases' => ['other.example'],
                'channel' => 'beta',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $site = Site::query()->where('slug', 'izyem')->firstOrFail();
        $this->assertTrue($site->domains()->where('domain', 'other.example')->where('is_primary', false)->exists());
        $this->assertTrue($site->domains()->where('domain', 'www.other.example')->where('is_www', true)->exists());
        $this->assertSame('izyem.test', $site->primary_domain);
    }

    public function test_detail_add_domain_on_another_apex_opens_its_own_zone_and_redeploys(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zoneStatus: 'pending', zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $response = $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.domains.store', $site), [
                'domain' => 'cukurova.example',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('redeploy', 'redeployed');

        $this->assertStringContainsString('ada.ns.cloudflare.com', (string) $response->json('message'));

        $site->refresh();
        $this->assertSame('zone-existing', $site->cloudflare_zone_id, 'primary zone must not move to the alias apex');

        $alias = $site->domains()->where('domain', 'cukurova.example')->firstOrFail();
        $this->assertSame('zone-new', $alias->cloudflare_zone_id);
        $this->assertSame('pending', $alias->cloudflare_zone_status);
        $this->assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $alias->cloudflare_nameservers);
        $this->assertTrue($alias->zonePending());
        $this->assertSame('zone-new', $site->domains()->where('domain', 'www.cukurova.example')->value('cloudflare_zone_id'));
        $this->assertNull($site->domains()->where('domain', 'izyem.test')->value('cloudflare_zone_id'));

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones'
                && ($request->data()['name'] ?? null) === 'cukurova.example';
        });

        Http::assertSent(function (Request $request): bool {
            $domain = data_get($request->data(), 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && str_contains((string) $request->url(), '/applications/coolify-app-1')
                && is_string($domain)
                && str_contains($domain, 'https://cukurova.example')
                && str_contains($domain, 'https://www.cukurova.example')
                && str_contains($domain, 'https://izyem.test');
        });

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/deploy'));

        $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('data-domain-zone-pending="cukurova.example"', false)
            ->assertSee('ada.ns.cloudflare.com', false);
    }

    public function test_edit_form_alias_change_writes_dns_binds_coolify_and_redeploys(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->put(route('ops.sites.update', $site), [
                'slug' => 'izyem',
                'name' => 'Izyem',
                'domain' => 'izyem.test',
                'aliases' => ['shop.izyem.test'],
                'channel' => 'beta',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('ops.sites.show', $site))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, __('sites.flash.domain_redeploy_queued')));

        $this->assertTrue($site->domains()->where('domain', 'shop.izyem.test')->whereNotNull('verified_at')->exists());

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/dns_records')
                && in_array((string) ($request->data()['name'] ?? ''), ['shop', 'www.shop'], true);
        });

        Http::assertSent(function (Request $request): bool {
            $domain = data_get($request->data(), 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && str_contains((string) $request->url(), '/applications/coolify-app-1')
                && is_string($domain)
                && str_contains($domain, 'https://shop.izyem.test');
        });

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/deploy'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.redeployed', 'subject_id' => $site->id]);
    }

    public function test_edit_form_alias_removal_releases_cloudflare_records(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
            ['domain' => 'shop.izyem.test'],
            ['domain' => 'www.shop.izyem.test', 'is_www' => true],
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'api.cloudflare.com')) {
                if ($request->method() === 'GET' && str_contains($url, '/dns_records')) {
                    $name = (string) ($request->data()['name'] ?? '');
                    $ids = ['shop.izyem.test' => 'rec-shop', 'www.shop.izyem.test' => 'rec-www-shop'];

                    return Http::response([
                        'success' => true,
                        'result' => isset($ids[$name]) ? [['id' => $ids[$name], 'type' => 'A', 'name' => $name, 'content' => '72.62.117.147']] : [],
                    ], 200);
                }

                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->put(route('ops.sites.update', $site), [
                'slug' => 'izyem',
                'name' => 'Izyem',
                'domain' => 'izyem.test',
                'aliases' => [],
                'channel' => 'beta',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error')
            ->assertRedirect(route('ops.sites.show', $site));

        $this->assertFalse($site->domains()->where('domain', 'shop.izyem.test')->exists());

        foreach (['rec-shop', 'rec-www-shop'] as $recordId) {
            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
                && str_ends_with($request->url(), '/zones/zone-existing/dns_records/'.$recordId));
        }
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && preg_match('#/zones/[^/]+$#', $request->url()) === 1);
    }

    public function test_edit_form_without_host_change_does_not_redeploy(): void
    {
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'coolify_app_uuid' => 'coolify-app-1',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
        ]);

        Http::fake();

        $this->actingAs($this->user(OpsRole::Operator))
            ->put(route('ops.sites.update', $site), [
                'slug' => 'izyem',
                'name' => 'Izyem renamed',
                'domain' => 'izyem.test',
                'aliases' => [],
                'channel' => 'beta',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('ops.sites.show', $site));

        Http::assertNothingSent();
    }

    public function test_create_and_detail_offer_multiple_domains_and_dns_confirm(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'temporary_domain' => 'amber-harbor.codron.co',
            'cloudflare_zone_status' => 'pending',
        ]);

        $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.create'))
            ->assertOk()
            ->assertSee('name="aliases[]"', false)
            ->assertSee(__('sites.form.aliases'), false);

        $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee(route('ops.sites.domains.store', $site), false)
            ->assertSee(route('ops.sites.cloudflare.dns', $site), false)
            ->assertSee(__('sites.landing.confirm_dns'), false)
            ->assertSee('amber-harbor.codron.co', false);
    }

    public function test_pending_zone_provisions_app_on_temp_host_and_keeps_customer_primary(): void
    {
        $this->seedCloudflare();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zoneCreateStatus: 200, zoneStatus: 'pending', zonesByName: [
                    'codron.co' => $this->zonePayload('zone-codron', 'codron.co', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $site = $this->draftSite(['primary_domain' => 'izyem.test']);

        $this->actingAs($this->user(OpsRole::Operator))
            ->post(route('ops.sites.provision', $site))
            ->assertRedirect(route('ops.sites.show', $site));

        $site->refresh();
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertSame('izyem.test', $site->primary_domain);
        $this->assertSame('pending', $site->cloudflare_zone_status);
        $this->assertNotNull($site->temporary_domain);
        $this->assertMatchesRegularExpression('/^[a-z]+-[a-z]+\.codron\.co$/', (string) $site->temporary_domain);
        $this->assertTrue($site->domains()->where('domain', $site->temporary_domain)->where('is_temporary', true)->exists());
        $this->assertSame('coolify-app-1', $site->coolify_app_uuid);

        Http::assertSent(function (Request $request) use ($site): bool {
            $body = $request->data();
            $domain = data_get($body, 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && $request->url() === 'https://coolify.test/api/v1/applications/coolify-app-1'
                && is_string($domain)
                && str_contains($domain, (string) $site->temporary_domain)
                && ! str_contains($domain, 'izyem.test');
        });

        Http::assertNotSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/applications/')
                && array_key_exists('docker_compose_domains', $request->data());
        });
    }

    public function test_dns_confirm_stays_paused_while_zone_is_pending(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-new',
            'cloudflare_zone_status' => 'pending',
            'temporary_domain' => 'amber-harbor.codron.co',
            'coolify_app_uuid' => 'coolify-app-1',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->create([
            'domain' => 'amber-harbor.codron.co',
            'is_primary' => false,
            'is_temporary' => true,
        ]);

        Http::fake(function (Request $request) {
            return $this->cloudflareResponse($request, zoneStatus: 'pending', zonesByName: [
                'izyem.test' => $this->zonePayload('zone-new', 'izyem.test', 'pending'),
            ]);
        });

        $this->actingAs($this->user(OpsRole::Operator, ['locale' => 'tr']))
            ->postJson(route('ops.sites.cloudflare.dns', $site))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ready', false);

        $site->refresh();
        $this->assertSame('amber-harbor.codron.co', $site->temporary_domain);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'coolify.test'));
    }

    public function test_dns_confirm_removes_temp_and_binds_apex_plus_www_on_coolify(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-new',
            'cloudflare_zone_status' => 'pending',
            'temporary_domain' => 'amber-harbor.codron.co',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true, 'is_www' => false],
            ['domain' => 'www.izyem.test', 'is_primary' => false, 'is_www' => true],
            ['domain' => 'amber-harbor.codron.co', 'is_primary' => false, 'is_temporary' => true],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zoneStatus: 'active', zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-new', 'izyem.test', 'active'),
                    'codron.co' => $this->zonePayload('zone-codron', 'codron.co', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.cloudflare.dns', $site))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ready', true);

        $site->refresh();
        $this->assertNull($site->temporary_domain);
        $this->assertSame('active', $site->cloudflare_zone_status);
        $this->assertFalse($site->domains()->where('is_temporary', true)->exists());
        $this->assertSame('izyem.test', $site->primary_domain);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $domain = data_get($body, 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && $request->url() === 'https://coolify.test/api/v1/applications/coolify-app-1'
                && is_string($domain)
                && str_contains($domain, 'https://izyem.test')
                && str_contains($domain, 'https://www.izyem.test')
                && ! str_contains($domain, 'amber-harbor.codron.co');
        });
    }

    public function test_detail_add_domain_writes_www_to_cloudflare_and_coolify(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.domains.store', $site), [
                'domain' => 'shop.izyem.test',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('redeploy', 'redeployed');

        $this->assertTrue($site->domains()->where('domain', 'shop.izyem.test')->whereNotNull('verified_at')->exists());
        $this->assertTrue($site->domains()->where('domain', 'www.shop.izyem.test')->exists());
        $this->assertNull($site->domains()->where('domain', 'shop.izyem.test')->value('cloudflare_zone_id'));

        // Coolify only regenerates Traefik labels on deploy; a PATCH alone leaves the host dark.
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/deploy'));
        $this->assertDatabaseHas('deployments', ['site_id' => $site->id, 'coolify_deployment_uuid' => 'dep-1']);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || ! str_contains($request->url(), '/dns_records')) {
                return false;
            }

            $name = (string) ($request->data()['name'] ?? '');

            return in_array($name, ['shop', 'www.shop'], true);
        });

        Http::assertSent(function (Request $request): bool {
            $domain = data_get($request->data(), 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && str_contains((string) $request->url(), '/applications/coolify-app-1')
                && is_string($domain)
                && str_contains($domain, 'shop.izyem.test')
                && str_contains($domain, 'www.shop.izyem.test');
        });
    }

    public function test_detail_remove_domain_drops_alias_and_www_releases_dns_and_redeploys(): void
    {
        $this->seedCloudflare();
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
            ['domain' => 'shop.izyem.test'],
            ['domain' => 'www.shop.izyem.test', 'is_www' => true],
        ]);
        $alias = $site->domains()->where('domain', 'shop.izyem.test')->firstOrFail();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'api.cloudflare.com')) {
                if ($request->method() === 'GET' && str_contains($url, '/dns_records')) {
                    $name = (string) ($request->data()['name'] ?? '');
                    $records = [
                        'shop.izyem.test' => [['id' => 'rec-shop', 'type' => 'A', 'name' => 'shop.izyem.test', 'content' => '72.62.117.147']],
                        'www.shop.izyem.test' => [['id' => 'rec-www-shop', 'type' => 'A', 'name' => 'www.shop.izyem.test', 'content' => '72.62.117.147']],
                    ];

                    return Http::response(['success' => true, 'result' => $records[$name] ?? []], 200);
                }

                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->deleteJson(route('ops.sites.domains.destroy', [$site, $alias]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'status')
            ->assertJsonPath('redeploy', 'redeployed');

        $this->assertFalse($site->domains()->where('domain', 'shop.izyem.test')->exists());
        $this->assertFalse($site->domains()->where('domain', 'www.shop.izyem.test')->exists());
        $this->assertTrue($site->domains()->where('domain', 'izyem.test')->exists());
        $this->assertTrue($site->domains()->where('domain', 'www.izyem.test')->exists());

        foreach (['rec-shop', 'rec-www-shop'] as $recordId) {
            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
                && str_ends_with($request->url(), '/zones/zone-existing/dns_records/'.$recordId));
        }

        Http::assertSent(function (Request $request): bool {
            $domain = data_get($request->data(), 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && str_contains((string) $request->url(), '/applications/coolify-app-1')
                && is_string($domain)
                && str_contains($domain, 'https://izyem.test')
                && ! str_contains($domain, 'shop.izyem.test');
        });
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/deploy'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'site.domain_removed', 'subject_id' => $site->id]);
    }

    public function test_primary_domain_and_its_www_cannot_be_removed(): void
    {
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
        ]);

        Http::fake();

        foreach (['izyem.test', 'www.izyem.test'] as $host) {
            $row = $site->domains()->where('domain', $host)->firstOrFail();

            $this->actingAs($this->user(OpsRole::Operator))
                ->deleteJson(route('ops.sites.domains.destroy', [$site, $row]))
                ->assertStatus(422)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('message', __('sites.form.domain_primary_locked'));
        }

        $this->assertSame(2, $site->domains()->count());
        Http::assertNothingSent();
    }

    public function test_domain_from_another_site_is_not_found_and_viewer_is_forbidden(): void
    {
        $site = $this->draftSite(['primary_domain' => 'izyem.test']);
        $other = $this->draftSite(['slug' => 'other', 'name' => 'Other', 'primary_domain' => 'other.test']);
        $foreign = $other->domains()->create(['domain' => 'shop.other.test']);
        $own = $site->domains()->create(['domain' => 'shop.izyem.test']);

        Http::fake();

        $this->actingAs($this->user(OpsRole::Operator))
            ->deleteJson(route('ops.sites.domains.destroy', [$site, $foreign]))
            ->assertNotFound();

        $this->actingAs($this->user(OpsRole::Viewer))
            ->deleteJson(route('ops.sites.domains.destroy', [$site, $own]))
            ->assertForbidden();

        $this->assertTrue($other->domains()->where('domain', 'shop.other.test')->exists());
        $this->assertTrue($site->domains()->where('domain', 'shop.izyem.test')->exists());
    }

    public function test_detail_offers_remove_only_on_alias_rows(): void
    {
        $site = $this->draftSite(['primary_domain' => 'izyem.test']);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
            ['domain' => 'shop.izyem.test'],
        ]);

        $html = $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        $shop = $site->domains()->where('domain', 'shop.izyem.test')->firstOrFail();
        $primary = $site->domains()->where('domain', 'izyem.test')->firstOrFail();
        $www = $site->domains()->where('domain', 'www.izyem.test')->firstOrFail();

        // Quoted: the redirect switch URL (/domains/{id}/redirect) starts with the destroy URL.
        $this->assertStringContainsString('"'.route('ops.sites.domains.destroy', [$site, $shop]).'"', $html);
        $this->assertStringNotContainsString('"'.route('ops.sites.domains.destroy', [$site, $primary]).'"', $html);
        $this->assertStringNotContainsString('"'.route('ops.sites.domains.destroy', [$site, $www]).'"', $html);
    }

    public function test_make_primary_keeps_old_primary_as_alias_rebinds_redeploys_and_moves_the_agent(): void
    {
        $this->seedCloudflare();
        $site = $this->liveSiteWithAlias('shop.izyem.test');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $row = $site->domains()->where('domain', 'shop.izyem.test')->firstOrFail();

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.domains.primary', [$site, $row]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('redeploy', 'redeployed')
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, __('sites.flash.domain_promoted', ['host' => 'shop.izyem.test', 'previous' => 'izyem.test'])));

        $site->refresh();
        $this->assertSame('shop.izyem.test', $site->primary_domain);
        $this->assertSame(1, $site->domains()->where('is_primary', true)->count());
        $this->assertTrue($site->domains()->where('domain', 'shop.izyem.test')->where('is_primary', true)->exists());
        $this->assertTrue($site->domains()->where('domain', 'izyem.test')->where('is_primary', false)->exists());
        $this->assertSame('https://shop.izyem.test', $site->agent_base_url);

        Http::assertSent(function (Request $request): bool {
            $domain = data_get($request->data(), 'docker_compose_domains.0.domain');

            return $request->method() === 'PATCH'
                && str_contains((string) $request->url(), '/applications/coolify-app-1')
                && is_string($domain)
                && str_contains($domain, 'https://shop.izyem.test')
                && str_contains($domain, 'https://izyem.test');
        });
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/deploy'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.domain_changed', 'subject_id' => $site->id]);
    }

    public function test_make_primary_on_a_pending_apex_waits_for_dns_and_keeps_the_agent(): void
    {
        $this->seedCloudflare();
        $site = $this->liveSiteWithAlias('cukurova.example');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zoneStatus: 'pending', zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $row = $site->domains()->where('domain', 'cukurova.example')->firstOrFail();

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.domains.primary', [$site, $row]))
            ->assertOk()
            ->assertJsonPath('redeploy', 'waiting_dns');

        $site->refresh();
        $this->assertSame('cukurova.example', $site->primary_domain);
        $this->assertSame('pending', $site->cloudflare_zone_status);
        // Coolify still serves the old hosts until DNS confirm, so the agent stays on them.
        $this->assertSame('https://izyem.test', $site->agent_base_url);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_contains((string) $request->url(), '/applications/coolify-app-1'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/deploy'));
    }

    public function test_primary_www_and_foreign_rows_cannot_be_made_primary(): void
    {
        $site = $this->liveSiteWithAlias('shop.izyem.test');
        $other = $this->draftSite(['slug' => 'other', 'name' => 'Other', 'primary_domain' => 'other.test']);
        $foreign = $other->domains()->create(['domain' => 'shop.other.test']);

        Http::fake();

        foreach (['izyem.test', 'www.izyem.test', 'www.shop.izyem.test'] as $host) {
            $row = $site->domains()->where('domain', $host)->firstOrFail();
            $this->actingAs($this->user(OpsRole::Operator))
                ->postJson(route('ops.sites.domains.primary', [$site, $row]))
                ->assertStatus(422)
                ->assertJsonPath('message', __('sites.form.domain_promote_invalid'));
        }

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.domains.primary', [$site, $foreign]))
            ->assertNotFound();

        $row = $site->domains()->where('domain', 'shop.izyem.test')->firstOrFail();
        $this->actingAs($this->user(OpsRole::Viewer))
            ->postJson(route('ops.sites.domains.primary', [$site, $row]))
            ->assertForbidden();

        $this->assertSame('izyem.test', $site->fresh()->primary_domain);
        Http::assertNothingSent();
    }

    public function test_detail_offers_make_primary_only_on_extra_non_www_rows(): void
    {
        $site = $this->liveSiteWithAlias('shop.izyem.test');
        Http::fake();

        $html = (string) $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        foreach ($site->domains()->get() as $row) {
            $url = route('ops.sites.domains.primary', [$site, $row]);
            if ($row->domain === 'shop.izyem.test') {
                $this->assertStringContainsString($url, $html);
            } else {
                $this->assertStringNotContainsString($url, $html, $row->domain);
            }
        }
    }

    public function test_edit_form_primary_change_moves_the_agent_after_the_bind(): void
    {
        $this->seedCloudflare();
        $site = $this->liveSiteWithAlias('shop.izyem.test');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return $this->cloudflareResponse($request, zonesByName: [
                    'izyem.test' => $this->zonePayload('zone-existing', 'izyem.test', 'active'),
                ]);
            }

            return $this->coolifyHappyPath($request);
        });

        $this->actingAs($this->user(OpsRole::Operator))
            ->put(route('ops.sites.update', $site), [
                'slug' => 'izyem',
                'name' => 'Izyem',
                'domain' => 'shop.izyem.test',
                'aliases' => ['izyem.test'],
                'channel' => 'beta',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('ops.sites.show', $site));

        $this->assertSame('https://shop.izyem.test', $site->fresh()->agent_base_url);
    }

    public function test_viewer_cannot_confirm_dns_or_add_domain(): void
    {
        $site = $this->draftSite();

        $this->actingAs($this->user(OpsRole::Viewer))
            ->postJson(route('ops.sites.cloudflare.dns', $site))
            ->assertForbidden();

        $this->actingAs($this->user(OpsRole::Viewer))
            ->postJson(route('ops.sites.domains.store', $site), ['domain' => 'shop.izyem.test'])
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function liveSiteWithAlias(string $alias): Site
    {
        $site = $this->draftSite([
            'primary_domain' => 'izyem.test',
            'cloudflare_zone_id' => 'zone-existing',
            'cloudflare_zone_status' => 'active',
            'coolify_app_uuid' => 'coolify-app-1',
            'coolify_server_uuid' => 'srv_test',
            'agent_base_url' => 'https://izyem.test',
            'status' => SiteStatus::Active,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
            ['domain' => $alias],
            ['domain' => 'www.'.$alias, 'is_www' => true],
        ]);

        return $site;
    }

    private function draftSite(array $overrides = []): Site
    {
        return Site::factory()->create(array_merge([
            'slug' => 'izyem',
            'name' => 'Izyem',
            'primary_domain' => 'shop.izyem.example.test',
            'channel' => Channel::Beta,
            'status' => SiteStatus::Draft,
            'coolify_server_uuid' => 'srv_test',
        ], $overrides));
    }

    private function user(OpsRole $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role->value);

        return $user;
    }

    private function seedCloudflare(): void
    {
        CloudflareSetting::factory()->create([
            'account_id' => self::ACCOUNT_ID,
            'api_token' => self::CF_TOKEN,
            'origin_ipv4' => '72.62.117.147',
            'wildcard_domain' => 'codron.co',
            'is_enabled' => true,
            'is_default' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function zonePayload(string $id, string $name, string $status = 'active'): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'status' => $status,
            'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $zonesByName
     */
    private function cloudflareResponse(
        Request $request,
        int $zoneCreateStatus = 200,
        string $zoneStatus = 'active',
        array $zonesByName = [],
    ): PromiseInterface {
        $url = $request->url();
        $method = $request->method();

        if ($method === 'GET' && preg_match('#/client/v4/zones/([a-z0-9-]+)$#', $url, $matches) === 1) {
            foreach ($zonesByName as $zone) {
                if (($zone['id'] ?? '') === $matches[1]) {
                    return Http::response(['success' => true, 'result' => $zone], 200);
                }
            }

            return Http::response(['success' => true, 'result' => $this->zonePayload($matches[1], 'izyem.test', $zoneStatus)], 200);
        }

        if ($method === 'GET' && preg_match('#/client/v4/zones(\?|$)#', $url) === 1) {
            $name = strtolower((string) ($request->data()['name'] ?? ''));
            $zone = $zonesByName[$name] ?? null;

            return Http::response([
                'success' => true,
                'result' => $zone !== null ? [$zone] : [],
            ], 200);
        }

        if ($method === 'POST' && $url === 'https://api.cloudflare.com/client/v4/zones') {
            $name = strtolower((string) ($request->data()['name'] ?? 'created.test'));

            return Http::response([
                'success' => true,
                'result' => $this->zonePayload('zone-new', $name, $zoneStatus),
            ], $zoneCreateStatus === 403 ? 403 : 200);
        }

        if ($method === 'GET' && str_contains($url, '/dns_records')) {
            return Http::response(['success' => true, 'result' => []], 200);
        }

        if (in_array($method, ['POST', 'PUT', 'DELETE'], true) && str_contains($url, '/dns_records')) {
            return Http::response(['success' => true, 'result' => ['id' => 'rec-1']], 200);
        }

        return Http::response(['success' => false, 'errors' => [['message' => 'unexpected '.$url]]], 404);
    }

    private function coolifyHappyPath(Request $request): PromiseInterface
    {
        $url = $request->url();
        $method = $request->method();

        if ($method === 'POST' && str_contains($url, '/applications/')) {
            return Http::response([
                'uuid' => 'coolify-app-1',
                'name' => 'deamon-izyem',
                'git_branch' => 'beta',
                'build_pack' => 'dockercompose',
            ], 201);
        }

        if ($method === 'GET' && str_contains($url, '/envs')) {
            return Http::response([], 200);
        }

        if ($method === 'PATCH' && str_contains($url, '/envs/bulk')) {
            return Http::response([], 200);
        }

        if ($method === 'PATCH' && preg_match('#/applications/[^/]+$#', $url) === 1) {
            return Http::response([
                'uuid' => 'coolify-app-1',
                'docker_compose_domains' => data_get($request->data(), 'docker_compose_domains', []),
            ], 200);
        }

        if ($method === 'POST' && str_contains($url, '/deploy')) {
            return Http::response([
                'deployments' => [['deployment_uuid' => 'dep-1']],
            ], 200);
        }

        if ($method === 'GET' && str_contains($url, '/deployments/dep-1')) {
            return Http::response(['uuid' => 'dep-1', 'status' => 'finished'], 200);
        }

        return Http::response(['error' => 'unexpected '.$url], 404);
    }
}
