<?php

namespace Tests\Feature\Sites;

use App\Enums\Channel;
use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteDomainRedirectToggleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_detail_renders_redirect_switch_only_on_extra_hosts(): void
    {
        $site = $this->site();
        $site->domains()->where('domain', 'shop.izyem.test')->update(['redirect_to_primary' => false]);

        $html = (string) $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        $switches = $this->switches($html);

        $this->assertSame(['www.izyem.test', 'shop.izyem.test'], array_keys($switches));
        $this->assertSame('true', $switches['www.izyem.test']['checked']);
        $this->assertSame('false', $switches['shop.izyem.test']['checked']);
        $this->assertFalse($switches['www.izyem.test']['disabled']);
        $this->assertStringContainsString(__('sites.detail.domain_redirect_label'), $html);

        foreach (['izyem.test', 'preview.codron.test'] as $host) {
            $row = $site->domains()->where('domain', $host)->firstOrFail();
            $this->assertStringNotContainsString(route('ops.sites.domains.redirect', [$site, $row]), $html, $host);
        }
    }

    public function test_viewer_sees_the_switch_disabled(): void
    {
        $site = $this->site();

        $html = (string) $this->actingAs($this->user(OpsRole::Viewer))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        $switches = $this->switches($html);
        $this->assertNotEmpty($switches);
        foreach ($switches as $host => $switch) {
            $this->assertTrue($switch['disabled'], $host);
        }
    }

    public function test_pending_hint_shows_while_redirect_is_on_but_not_effective(): void
    {
        // A site still on its temporary preview redirects nothing yet.
        $site = $this->site();

        $html = (string) $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        $this->assertSame([], $site->fresh()->primaryRedirectHosts());
        $this->assertStringContainsString(e(__('sites.detail.domain_redirect_reasons.site_waiting_on_dns')).'</span>', $html);
    }

    public function test_alias_off_with_its_www_twin_on_is_spelled_out_on_both_rows(): void
    {
        $site = $this->site();
        $site->update(['temporary_domain' => null, 'cms_canonical_host' => 'izyem.test']);
        $site->domains()->where('is_temporary', true)->delete();
        $site->domains()->create(['domain' => 'www.shop.izyem.test', 'is_www' => true]);
        $site->domains()->where('domain', 'shop.izyem.test')->update(['redirect_to_primary' => false]);

        $html = (string) $this->actingAs($this->user(OpsRole::Operator))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->getContent();

        $this->assertSame(['www.izyem.test', 'www.shop.izyem.test'], $site->fresh()->primaryRedirectHosts());
        $this->assertStringContainsString(e(__('sites.detail.domain_redirect_twin_on', ['host' => 'www.shop.izyem.test'])), $html);
        $this->assertStringContainsString(e(__('sites.detail.domain_redirect_apex_off', ['host' => 'shop.izyem.test'])), $html);

        $this->actingAs($this->user(OpsRole::Operator))
            ->patchJson(route('ops.sites.domains.redirect', [$site, $site->domains()->where('domain', 'shop.izyem.test')->sole()]), ['enabled' => false])
            ->assertJsonPath('changed', false)
            ->assertJsonPath('reason', 'off')
            ->assertJsonPath('twin_redirected', true);
    }

    public function test_patch_json_turns_the_redirect_off_and_on(): void
    {
        $site = $this->site();
        $row = $site->domains()->where('domain', 'shop.izyem.test')->firstOrFail();
        $this->assertTrue($row->redirectsToPrimary());

        $this->actingAs($this->user(OpsRole::Operator))
            ->patchJson(route('ops.sites.domains.redirect', [$site, $row]), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('domain', 'shop.izyem.test')
            ->assertJsonPath('redirect_to_primary', false)
            ->assertJsonPath('effective', false)
            ->assertJsonPath('changed', true);

        $this->assertFalse((bool) $row->fresh()->redirect_to_primary);

        $this->actingAs($this->user(OpsRole::Operator))
            ->patchJson(route('ops.sites.domains.redirect', [$site, $row]), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('redirect_to_primary', true);

        $this->assertTrue((bool) $row->fresh()->redirect_to_primary);
        Http::assertNothingSent();
    }

    public function test_patch_json_rejects_the_primary_host(): void
    {
        $site = $this->site();
        $row = $site->domains()->where('domain', 'izyem.test')->firstOrFail();

        $this->actingAs($this->user(OpsRole::Operator))
            ->patchJson(route('ops.sites.domains.redirect', [$site, $row]), ['enabled' => false])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    /**
     * @return array<string, array{checked: string, disabled: bool}>
     */
    private function switches(string $html): array
    {
        preg_match_all('/<button[^>]*data-domain-redirect-toggle[^>]*>/s', $html, $matches);
        $switches = [];
        foreach ($matches[0] as $tag) {
            preg_match('/data-domain-host="([^"]+)"/', $tag, $host);
            preg_match('/aria-checked="(true|false)"/', $tag, $checked);
            $switches[$host[1]] = [
                'checked' => $checked[1],
                'disabled' => (bool) preg_match('/\sdisabled(\s|=|>)/', $tag),
            ];
        }

        return $switches;
    }

    /**
     * Site without a Coolify app: bindAndRedeploy is a no-op, so no HTTP leaves the test.
     */
    private function site(): Site
    {
        $site = Site::factory()->create([
            'slug' => 'izyem',
            'name' => 'Izyem',
            'primary_domain' => 'izyem.test',
            'temporary_domain' => 'preview.codron.test',
            'channel' => Channel::Beta,
            'status' => SiteStatus::Draft,
            'coolify_server_uuid' => 'srv_test',
            'coolify_app_uuid' => null,
        ]);
        $site->domains()->createMany([
            ['domain' => 'izyem.test', 'is_primary' => true],
            ['domain' => 'www.izyem.test', 'is_www' => true],
            ['domain' => 'shop.izyem.test'],
            ['domain' => 'preview.codron.test', 'is_temporary' => true],
        ]);

        return $site;
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
