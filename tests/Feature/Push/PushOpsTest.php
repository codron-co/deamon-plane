<?php

namespace Tests\Feature\Push;

use App\Enums\OpsRole;
use App\Jobs\ConfigureSiteAppJob;
use App\Models\AuditLog;
use App\Models\PushCredential;
use App\Models\PushGatewaySetting;
use App\Models\SiteMobileApp;
use App\Services\Sites\SiteSettingsAfterDeploy;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class PushOpsTest extends PushTestCase
{
    /** @return array<string, mixed> */
    private function apnsForm(?string $pem = null): array
    {
        return ['kind' => 'apns', 'label' => 'CodRon ekibi', 'key_id' => 'ABCDE12345', 'team_id' => 'TEAM123456', 'environment' => 'all', 'key_file' => UploadedFile::fake()->createWithContent('AuthKey.p8', $pem ?? self::pem())];
    }

    public function test_only_the_super_admin_changes_anything(): void
    {
        Http::fake();
        $site = $this->site();
        $this->register($site);
        $key = PushCredential::query()->where('kind', 'apns')->firstOrFail();

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $this->actingAs($this->user($role));
            $this->assertNoKey((string) $this->get(route('ops.push-gateway.edit'))->assertOk()->assertSee('2345')->getContent());
            $this->get(route('ops.sites.show', $site))->assertOk()->assertSee(self::BUNDLE)->assertDontSee(route('ops.sites.app.update', $site).'"', false);
            $this->put(route('ops.push-gateway.pause'), ['paused' => 1])->assertForbidden();
            $this->post(route('ops.push-gateway.keys.store'), $this->apnsForm())->assertForbidden();
            $this->put(route('ops.push-gateway.keys.replace', $key), $this->apnsForm())->assertForbidden();
            $this->delete(route('ops.push-gateway.keys.destroy', $key))->assertForbidden();
            $this->put(route('ops.sites.app.update', $site), ['push_enabled' => 0])->assertForbidden();
            $this->post(route('ops.sites.app.push', $site))->assertForbidden();
        }
        $this->assertFalse(PushGatewaySetting::current()->isPaused());
        $this->assertTrue(SiteMobileApp::forSite($site)->push_enabled);
        Http::assertNothingSent();
    }

    public function test_a_key_goes_in_and_never_comes_out(): void
    {
        Log::spy();
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->post(route('ops.push-gateway.keys.store'), $this->apnsForm())->assertRedirect(route('ops.push-gateway.edit'))->assertSessionHas('status');
        $this->post(route('ops.push-gateway.keys.store'), ['kind' => 'fcm', 'label' => 'Google', 'account_file' => UploadedFile::fake()->createWithContent('key.json', (string) json_encode(self::account()))])->assertSessionHasNoErrors();

        [$apns, $fcm] = PushCredential::query()->orderBy('kind')->get()->all();
        $this->assertSame(['2345', '9f3a'], [$apns->last4, $fcm->last4]);
        $this->assertNotNull($apns->apnsKey());
        $this->assertNotNull($fcm->fcmAccount());
        $this->assertNoKey((string) json_encode([$apns->getAttributes(), $fcm->getAttributes(), $apns->toArray()]));

        $this->put(route('ops.push-gateway.keys.replace', $apns), ['key_id' => 'ZZZZZ67890'] + $this->apnsForm())->assertSessionHasNoErrors();
        $this->assertSame(['7890', 'ZZZZZ67890'], [$apns->refresh()->last4, $apns->apnsKey()?->keyId]);

        $texts = [
            (string) $this->get(route('ops.push-gateway.edit'))->assertOk()->assertSee('7890')->getContent(),
            (string) $this->getJson(route('ops.push-gateway.edit'))->assertOk()->assertJsonPath('keys.0.last4', '7890')->getContent(),
            AuditLog::query()->get()->toJson(),
        ];
        foreach ($texts as $text) {
            $this->assertNoKey($text);
            $this->assertStringNotContainsString('ZZZZZ67890', $text);
        }
        $this->assertSame(['push_gateway.key_added', 'push_gateway.key_added', 'push_gateway.key_replaced'], AuditLog::query()->orderBy('id')->pluck('action')->all());
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_wrong_file_is_refused_without_showing_it(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        foreach ([self::pem('secp384r1'), self::pem('rsa'), 'gizli-deger'] as $content) {
            $answer = $this->postJson(route('ops.push-gateway.keys.store'), $this->apnsForm($content))->assertStatus(422)->assertJsonValidationErrors('key_file');
            $this->assertNoKey((string) $answer->getContent());
            $this->assertStringNotContainsString('gizli-deger', (string) $answer->getContent());
        }
        $this->postJson(route('ops.push-gateway.keys.store'), ['kind' => 'fcm', 'label' => 'x', 'account_file' => UploadedFile::fake()->createWithContent('a.json', '{"type":"service_account"}')])
            ->assertStatus(422)->assertJsonValidationErrors('account_file');
        $this->assertSame(0, PushCredential::query()->count());
    }

    public function test_a_key_in_use_stays_and_the_stop_switch_is_audited(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $app = $this->register($this->site());
        $used = $app->apnsProduction;
        $free = $this->apnsCredential('sandbox');

        $this->delete(route('ops.push-gateway.keys.destroy', $used))->assertSessionHas('error');
        $this->delete(route('ops.push-gateway.keys.destroy', $free))->assertSessionHas('status');
        $this->assertNotNull($used->fresh());
        $this->assertNull($free->fresh());

        $this->put(route('ops.push-gateway.pause'), ['paused' => 1])->assertSessionHas('status');
        $this->assertTrue(PushGatewaySetting::current()->isPaused());
        $this->put(route('ops.push-gateway.pause'), ['paused' => 0]);
        $this->assertFalse(PushGatewaySetting::current()->isPaused());
        $this->assertSame(1, AuditLog::query()->where('action', 'push_gateway.paused')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'push_gateway.resumed')->count());
    }

    public function test_saving_the_app_sends_the_identity_and_nothing_else(): void
    {
        $this->fakePush();
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $site = $this->site();
        $key = $this->apnsCredential();
        $hex = str_repeat('ab', 32);
        $print = implode(':', str_split(strtoupper($hex), 2));

        $this->put(route('ops.sites.app.update', $site), [
            'ios_bundle_id' => ' '.self::BUNDLE.' ', 'apple_team_id' => 'team123456', 'android_package' => 'tr.example.android',
            'android_sha256' => $hex."\n".$print, 'supported_tabs' => ['', 'shop', 'account'], 'push_enabled' => '1',
            'apns_production_key' => $key->id, 'apns_sandbox_key' => $key->id, 'fcm_key' => '',
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        Http::assertSent(function (Request $request) use ($print): bool {
            $this->assertSame(self::CONFIGURE, $request->url());
            $this->assertNotEmpty($request->header('X-Deamon-Signature'));
            $this->assertSame([
                'ios_bundle_id' => self::BUNDLE, 'apple_team_id' => 'TEAM123456', 'android_package' => 'tr.example.android',
                'android_sha256' => [$print], 'supported_tabs' => ['shop', 'account'],
            ], $request->data());

            return true;
        });
        $app = SiteMobileApp::forSite($site);
        $this->assertSame('ok', $app->pushState());
        $this->assertSame([$key->id, $key->id, null], [$app->apns_production_credential_id, $app->apns_sandbox_credential_id, $app->fcm_credential_id]);

        // Left out fields stay, an empty one is cleared.
        $this->put(route('ops.sites.app.update', $site), ['android_package' => '', 'supported_tabs' => ['']])->assertSessionHasNoErrors();
        $app->refresh();
        $this->assertSame([self::BUNDLE, null, [], true], [$app->ios_bundle_id, $app->android_package, $app->supported_tabs, $app->push_enabled]);
        $this->assertNoKey(AuditLog::query()->where('action', 'site.app.updated')->get()->toJson());
        $page = $this->get(route('ops.sites.show', $site))->assertOk()->assertSee('data-site-app-state="ok"', false);
        $this->assertNoKey((string) $page->getContent());
    }

    public function test_wrong_values_are_refused(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        Http::fake();
        $site = $this->site();
        $other = $this->site(['slug' => 'other', 'name' => 'Öteki Site', 'primary_domain' => 'other.example.test']);
        $this->register($other);
        $sandbox = $this->apnsCredential('sandbox');
        $fcm = PushCredential::query()->where('kind', 'fcm')->firstOrFail();

        foreach ([
            'ios_bundle_id' => ['tek', 'a b.c', self::BUNDLE], 'apple_team_id' => ['KISA'], 'android_package' => ['1a.b', 'tr.example.android'],
            'supported_tabs.0' => [['wallet']], 'android_sha256.0' => ['zz'],
            'apns_production_key' => [$sandbox->id, $fcm->id, 'yok'], 'fcm_key' => [$sandbox->id],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->put(route('ops.sites.app.update', $site), [explode('.', $field)[0] => $value])->assertSessionHasErrorsIn('site_app', $field);
            }
        }
        $this->put(route('ops.sites.app.update', $site), ['apple_team_id' => 'OTHER12345', 'apns_sandbox_key' => $sandbox->id])->assertSessionHasErrorsIn('site_app', 'apns_sandbox_key');
        $this->assertFalse(SiteMobileApp::forSite($site)->exists);
        Http::assertNothingSent();

        // The test site may share an app, on purpose only.
        Http::fake([self::CONFIGURE => Http::response(['ok' => true])]);
        $this->put(route('ops.sites.app.update', $site), ['ios_bundle_id' => self::BUNDLE, 'allow_shared' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(SiteMobileApp::forSite($site)->exists);
        $after = AuditLog::query()->where('action', 'site.app.updated')->latest('id')->firstOrFail()->after;
        $this->assertSame([true, ['other']], [$after['allow_shared'], $after['shared_with']]);

        // Another field of the shared record asks nothing again; a new shared app does.
        $this->put(route('ops.sites.app.update', $site), ['ios_bundle_id' => self::BUNDLE, 'push_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertFalse(AuditLog::query()->where('action', 'site.app.updated')->latest('id')->firstOrFail()->after['allow_shared']);
        $this->put(route('ops.sites.app.update', $site), ['android_package' => 'tr.example.android'])->assertSessionHasErrorsIn('site_app', 'android_package');
    }

    public function test_a_wrong_team_id_is_told_once_and_not_as_another_team(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $site = $this->site();
        $key = $this->apnsCredential();

        $this->from('/')->put(route('ops.sites.app.update', $site), [
            'ios_bundle_id' => self::BUNDLE, 'apple_team_id' => 'x', 'apns_production_key' => $key->id, 'apns_sandbox_key' => $key->id,
        ]);

        $this->assertSame([__('ops.invalid_format', ['attribute' => __('site_app.fields.apple_team_id')])], session('errors')->getBag('site_app')->all());
    }

    public function test_mcp_shares_an_app_only_with_danger_and_confirmation(): void
    {
        $this->fakePush();
        $site = $this->site();
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->register($other);
        $admin = $this->user(OpsRole::SuperAdmin);
        $share = ['site' => 'shop', 'ios_bundle_id' => self::BUNDLE];
        $danger = ['read', 'write', 'danger'];

        $this->assertTrue($this->mcp($admin, 'set_site_app', $share + ['allow_shared' => true], $danger)['isError']);
        $this->assertTrue($this->mcp($admin, 'set_site_app', $share, $danger)['isError']);
        $this->assertTrue($this->mcp($admin, 'share_site_app', $share + ['confirmed' => true])['isError'] ?? true);
        $this->assertTrue($this->mcp($admin, 'share_site_app', $share, $danger)['isError']);
        $this->assertTrue($this->mcp($admin, 'share_site_app', $share + ['confirmed' => false], $danger)['isError']);
        $this->assertTrue($this->mcp($this->user(OpsRole::Operator), 'share_site_app', $share + ['confirmed' => true], $danger)['isError'] ?? true);
        $this->assertFalse(SiteMobileApp::forSite($site)->exists);

        $this->assertFalse($this->mcp($admin, 'share_site_app', $share + ['confirmed' => true], $danger)['isError']);
        $this->assertSame(self::BUNDLE, SiteMobileApp::forSite($site)->ios_bundle_id);
        $after = AuditLog::query()->where('action', 'site.app.updated')->latest('id')->firstOrFail()->after;
        $this->assertSame([true, ['other']], [$after['allow_shared'], $after['shared_with']]);
    }

    public function test_an_older_cms_is_named_and_gets_the_record_after_its_update(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        Http::fakeSequence(self::CONFIGURE)->push(['message' => 'Not Found'], 404)->push('<html>', 502)->push(['ok' => true])->push(['ok' => true]);
        $site = $this->site();

        $this->put(route('ops.sites.app.update', $site), ['ios_bundle_id' => self::BUNDLE])
            ->assertSessionHas('warning', __('site_app.flash.saved_not_accepted', ['reason' => __('site_app.errors.cms_too_old')]));
        $this->assertSame(['failed', 'cms_too_old'], [SiteMobileApp::forSite($site)->pushState(), SiteMobileApp::forSite($site)->configure_error]);
        $this->get(route('ops.sites.show', $site))->assertOk()->assertSee(__('site_app.errors.cms_too_old'));
        $this->post(route('ops.sites.app.push', $site))->assertSessionHas('warning');
        $this->assertSame('http_502', SiteMobileApp::forSite($site)->configure_error);

        Queue::fake();
        app(SiteSettingsAfterDeploy::class)->dispatchMobileApp($site);
        Queue::assertPushed(ConfigureSiteAppJob::class, 1);
        app()->call([new ConfigureSiteAppJob((string) $site->id), 'handle']);
        $this->assertSame('ok', SiteMobileApp::forSite($site)->pushState());
        app(SiteSettingsAfterDeploy::class)->dispatchMobileApp($site);
        Queue::assertPushed(ConfigureSiteAppJob::class, 1);
        $this->post(route('ops.sites.app.push', $site))->assertSessionHas('status');
    }

    public function test_mcp_tools(): void
    {
        $this->fakePush();
        $site = $this->site();
        $admin = $this->user(OpsRole::SuperAdmin);
        $key = $this->apnsCredential();

        $saved = $this->mcp($admin, 'set_site_app', ['site' => 'shop', 'ios_bundle_id' => self::BUNDLE, 'apns_production_key' => $key->id, 'push_enabled' => true]);
        $this->assertFalse($saved['isError'], (string) json_encode($saved));
        $this->assertTrue($this->mcp($this->user(OpsRole::Operator), 'set_site_app', ['site' => 'shop', 'push_enabled' => false])['isError']);
        $this->assertTrue($this->mcp($admin, 'set_site_app', ['site' => 'shop', 'private_key' => 'x'])['isError']);
        $this->assertFalse($this->mcp($admin, 'push_site_app', ['site' => 'shop'])['isError']);

        $app = $this->mcp($admin, 'get_site_app', ['site' => 'shop'], ['read']);
        $this->assertSame([self::BUNDLE, '2345', 'ok'], [$app['structuredContent']['app']['ios_bundle_id'], $app['structuredContent']['app']['apns_production_key']['last4'], $app['structuredContent']['cms']['state']]);
        $gate = $this->mcp($admin, 'get_push_gateway', [], ['read']);
        $this->assertSame([false, 1, 1], [$gate['structuredContent']['paused'], $gate['structuredContent']['apps_push_enabled'], $gate['structuredContent']['keys'][0]['apps']]);
        $this->assertNoKey((string) json_encode([$saved, $app, $gate]));
        $this->assertTrue(SiteMobileApp::forSite($site)->push_enabled);
    }
}
