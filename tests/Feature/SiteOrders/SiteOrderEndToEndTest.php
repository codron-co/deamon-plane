<?php

namespace Tests\Feature\SiteOrders;

use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Mail\SiteOrderMail;
use App\Models\CloudflareSetting;
use App\Models\CoolifySetting;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Services\Themes\ThemeRolloutService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;

/** The webhook, the queue and the real provisioner together; Coolify, Cloudflare and the site answer from a fake. */
class SiteOrderEndToEndTest extends SiteOrderTestCase
{
    public function test_a_paid_order_becomes_an_open_site_without_anybody(): void
    {
        Mail::fake();
        $this->fakeSharedPlacement();
        CoolifySetting::factory()->create(['base_url' => 'https://coolify.test', 'api_token' => 'token-not-real', 'default_project_uuid' => 'proj_test', 'default_server_uuid' => 'srv_test']);
        CloudflareSetting::factory()->create(['account_id' => str_repeat('a1b2c3d4', 4), 'api_token' => 'cf-not-real', 'is_enabled' => true, 'is_default' => true]);
        $this->mock(ThemeRolloutService::class, fn (MockInterface $mock) => $mock->shouldReceive('assign')->once()->andReturnUsing(
            fn (Site $site, Theme $theme): SiteThemeInstallation => SiteThemeInstallation::query()->create(['site_id' => $site->id, 'theme_id' => $theme->id, 'ref' => 'main', 'status' => ThemeInstallationStatus::Active, 'is_active' => true]),
        ));
        Http::fake($this->answer(...));

        $this->hook($this->body())->assertCreated();
        // The queue is synchronous here; whatever waited goes on with the next minute.
        for ($minute = 0; $minute < 5 && SiteOrder::query()->sole()->status === SiteOrder::LAUNCHING; $minute++) {
            $this->travel(1)->minutes();
            $this->artisan('schedule:test', ['--name' => 'ops-site-orders-advance']);
        }

        $order = SiteOrder::query()->sole();
        $this->assertSame(SiteOrder::ACTIVE, $order->status, (string) json_encode($order->steps));
        $this->assertSame([SiteStatus::Active, 'coolify-app-1'], [$order->site->status, $order->site->coolify_app_uuid]);
        Mail::assertSent(SiteOrderMail::class, 1);

        $sent = fn (string $method, string $part): int => Http::recorded(fn (Request $request): bool => $request->method() === $method && str_contains($request->url(), $part))->count();
        $this->assertSame(1, $sent('POST', 'coolify.test/api/v1/applications/'));
        $this->assertSame(1, $sent('POST', 'ayse-cicek.sitehemen.com/internal/control/v1/admins'));

        // The zone's own `*` record answers: no record of its own and no mail records.
        $this->assertSame(0, $sent('POST', '/dns_records'));
        $this->assertSame(0, $sent('PUT', '/dns_records'));
    }

    private function answer(Request $request): mixed
    {
        $url = $request->url();
        $method = $request->method();

        if (str_contains($url, 'api.cloudflare.com')) {
            $zone = ['id' => 'zone-1', 'name' => 'sitehemen.com', 'name_servers' => ['a.ns.cloudflare.com', 'b.ns.cloudflare.com']];

            return match (true) {
                str_contains($url, '/dns_records') => Http::response(['success' => true, 'result' => $this->records($request)]),
                preg_match('#/zones/[a-z0-9-]+$#', $url) === 1 => Http::response(['success' => true, 'result' => $zone]),
                default => Http::response(['success' => true, 'result' => ($request->data()['name'] ?? '') === 'sitehemen.com' ? [$zone] : []]),
            };
        }

        if (str_starts_with($url, 'https://coolify.test')) {
            return match (true) {
                str_contains($url, '/envs') => Http::response([]),
                $method === 'POST' && str_contains($url, '/applications/') => Http::response(['uuid' => 'coolify-app-1', 'name' => 'deamon-ayse-cicek', 'git_branch' => 'beta', 'build_pack' => 'dockercompose'], 201),
                $method === 'PATCH' => Http::response(['uuid' => 'coolify-app-1']),
                $method === 'POST' && str_contains($url, '/deploy') => Http::response(['deployments' => [['resource_uuid' => 'coolify-app-1', 'deployment_uuid' => 'dep-1', 'message' => 'queued']]]),
                str_contains($url, '/deployments/dep-1') => Http::response(['uuid' => 'dep-1', 'status' => 'finished', 'commit' => 'abc123def']),
                default => Http::response(['error' => 'unexpected'], 404),
            };
        }

        return match (true) {
            str_ends_with($url, '/health') => Http::response(['ok' => true, 'deamon_version' => '2.1.0']),
            str_ends_with($url, '/admins') && $method === 'GET' => Http::response(['ok' => true, 'admins' => []]),
            str_ends_with($url, '/admins') => Http::response(['ok' => true, 'admin' => ['id' => 1, 'email' => 'ayse@example.test', 'password_is_set' => false]], 201),
            default => Http::response(['ok' => false], 404),
        };
    }

    /** @return list<array<string, mixed>> */
    private function records(Request $request): array
    {
        $record = ['id' => 'rec-star', 'type' => 'A', 'name' => '*.sitehemen.com', 'content' => CloudflareSetting::query()->sole()->resolvedOriginIpv4(), 'proxied' => false, 'ttl' => 1];
        $name = $request->data()['name'] ?? null;

        return $name === null || $name === $record['name'] ? [$record] : [];
    }
}
