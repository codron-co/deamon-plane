<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\PushSiteEntitlementsJob;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class SiteAgreementOpsTest extends SitePackageTestCase
{
    public function test_the_card_shows_the_agreement_usage_and_missing_prices(): void
    {
        Queue::fake();
        $site = $this->site(['last_health_at' => now(), 'last_health_payload' => [
            'ok' => true, 'deamon_version' => '9.9.9', 'entitlements' => ['assigned' => true, 'revision' => 1],
            'usage' => ['pages' => 16, 'languages' => 1, 'storage_mb' => 2048],
        ]]);
        $this->agree($site, 'kurumsal', ['mode' => 'enforce', 'note' => 'Yalnız Plane', 'ends_at' => '2026-01-01', 'starts_at' => '2025-01-01']);
        $admin = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($admin)->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('data-site-package', false)
            ->assertSee('data-package-slug="kurumsal"', false)
            ->assertSee('data-package-mode="enforce"', false)
            ->assertSee('data-package-push-state="pending"', false)
            ->assertSee(__('site_packages.card.price_missing', ['list' => 'Kurumsal']))
            ->assertSee(__('site_packages.card.ended'))
            ->assertSee('data-usage="pages" data-usage-state="over"', false)
            ->assertSee('data-package-editor', false)
            ->assertDontSee('site_packages.', false);

        // The fragment the page re-reads after a change is the card without the shell.
        $this->actingAs($admin)->get(route('ops.sites.agreement.panel', $site))
            ->assertOk()->assertSee('data-package-slug="kurumsal"', false)->assertDontSee('ops-sidebar', false);

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $this->actingAs($this->user($role))->get(route('ops.sites.show', $site))
                ->assertOk()->assertSee('data-package-slug="kurumsal"', false)->assertDontSee('data-package-editor', false);
        }
    }

    public function test_a_site_without_a_package_offers_one_to_the_super_admin_only(): void
    {
        $site = $this->site();

        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.sites.show', $site))
            ->assertOk()->assertSee(__('site_packages.card.none'))->assertSee('id="package-assign"', false);
        $this->actingAs($this->user(OpsRole::Operator))->get(route('ops.sites.show', $site))
            ->assertOk()->assertSee(__('site_packages.card.none'))->assertDontSee('id="package-assign"', false);
        $this->assertSame(0, SiteAgreement::query()->count());
    }

    public function test_only_the_super_admin_changes_the_agreement(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $addon = $this->addon('ek-dil');

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->getJson(route('ops.sites.agreement.show', $site))->assertOk()->assertJsonPath('agreement.package.slug', 'kurumsal');
            $this->actingAs($user)->getJson(route('ops.sites.usage', $site))->assertOk()->assertJsonPath('usage', null);
            $this->actingAs($user)->postJson(route('ops.sites.agreement.store', $site), ['site_package_id' => 'demo'])->assertForbidden();
            $this->actingAs($user)->putJson(route('ops.sites.agreement.update', $site), ['mode' => 'enforce'])->assertForbidden();
            $this->actingAs($user)->deleteJson(route('ops.sites.agreement.destroy', $site))->assertForbidden();
            $this->actingAs($user)->postJson(route('ops.sites.agreement.addons.store', [$site, $addon]))->assertForbidden();
            $this->actingAs($user)->deleteJson(route('ops.sites.agreement.addons.destroy', [$site, $addon]))->assertForbidden();
        }
        $this->actingAs($this->user(OpsRole::Viewer))->postJson(route('ops.sites.agreement.push', $site))->assertForbidden();

        $this->assertSame(1, $site->agreement()->value('revision'));
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['site.agreement.updated', 'site.agreement.addons_changed', 'site.agreement.removed'])->count());
    }

    public function test_the_super_admin_runs_the_whole_agreement_and_every_write_is_audited(): void
    {
        Queue::fake();
        $site = $this->site();
        $admin = $this->user(OpsRole::SuperAdmin);
        $this->actingAs($admin);

        $this->postJson(route('ops.sites.agreement.store', $site), ['site_package_id' => $this->package('kurumsal')->id])
            ->assertOk()->assertJsonPath('agreement.mode', 'observe')->assertJsonPath('agreement.starts_at', now()->toDateString());
        $this->putJson(route('ops.sites.agreement.update', $site), ['mode' => 'enforce', 'package_price' => '500', 'discount_type' => 'fixed', 'discount_value' => '50'])
            ->assertOk()->assertJsonPath('agreement.pricing.total', '450.00')->assertJsonPath('agreement.pricing.list_total', null);
        $this->postJson(route('ops.sites.agreement.addons.store', [$site, $this->addon('ek-dil')]), ['quantity' => 2, 'unit_price' => '25.00'])
            ->assertOk()->assertJsonPath('agreement.pricing.total', '500.00')->assertJsonPath('entitlements.limits.languages', 5);
        $this->deleteJson(route('ops.sites.agreement.addons.destroy', [$site, $this->addon('ek-dil')]))->assertOk()->assertJsonPath('entitlements.limits.languages', 3);
        $this->deleteJson(route('ops.sites.agreement.addons.destroy', [$site, $this->addon('ek-dil')]))->assertUnprocessable();
        $this->putJson(route('ops.sites.agreement.update', $site), ['discount_type' => 'none'])->assertOk()->assertJsonPath('agreement.discount_value', null);
        $this->deleteJson(route('ops.sites.agreement.destroy', $site))->assertOk()->assertJsonPath('agreement', null);
        $this->putJson(route('ops.sites.agreement.update', $site), ['mode' => 'observe'])->assertUnprocessable();

        $this->assertSame(
            ['site.agreement.assigned', 'site.agreement.updated', 'site.agreement.addons_changed', 'site.agreement.addons_changed', 'site.agreement.updated', 'site.agreement.removed'],
            AuditLog::query()->where('action', 'like', 'site.agreement.%')->where('actor_user_id', $admin->id)->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_bad_terms_are_refused(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['starts_at' => '2026-05-01']);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $put = fn (array $body) => $this->putJson(route('ops.sites.agreement.update', $site), $body);

        $put(['discount_type' => 'percent'])->assertJsonValidationErrors('discount_value');
        $put(['discount_type' => 'percent', 'discount_value' => 101])->assertJsonValidationErrors('discount_value');
        $put(['package_price' => -1])->assertJsonValidationErrors('package_price');
        $put(['mode' => 'block'])->assertJsonValidationErrors('mode');
        $put(['ends_at' => '2026-04-30'])->assertJsonValidationErrors('ends_at');
        $this->postJson(route('ops.sites.agreement.addons.store', [$site, $this->addon('ek-dil')]), ['quantity' => 0])->assertJsonValidationErrors('quantity');

        $this->addon('ek-dil')->update(['is_active' => false]);
        $this->postJson(route('ops.sites.agreement.addons.store', [$site, $this->addon('ek-dil')]))->assertUnprocessable();
        $this->assertSame(1, $site->agreement()->value('revision'));
    }

    public function test_an_inactive_package_stays_on_its_site_but_cannot_be_given_to_another(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $this->package('kurumsal')->update(['is_active' => false]);
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        $this->postJson(route('ops.sites.agreement.store', $site), ['site_package_id' => 'kurumsal', 'mode' => 'enforce'])->assertOk();
        $this->postJson(route('ops.sites.agreement.store', $other), ['site_package_id' => 'kurumsal'])->assertJsonValidationErrors('site_package_id');
    }

    public function test_create_form_lists_only_the_packages_the_role_may_choose(): void
    {
        $this->package('tek-sayfa')->update(['is_active' => false]);

        $this->actingAs($this->user(OpsRole::Operator))->get(route('ops.sites.create'))
            ->assertOk()->assertSee('name="site_package_id"', false)->assertSee('Kurumsal+')->assertDontSee('Tek Sayfa')->assertDontSee('Geliştirici');
        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.sites.create'))->assertOk()->assertSee('Geliştirici');
        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.sites.edit', $this->site()))->assertOk()->assertDontSee('name="site_package_id"', false);
    }

    public function test_a_new_site_needs_a_package_and_starts_enforced(): void
    {
        Queue::fake();
        $operator = $this->user(OpsRole::Operator);
        $payload = ['slug' => 'yeni', 'name' => 'Yeni', 'domain' => 'yeni.example.test', 'channel' => 'beta', 'coolify_server_uuid' => 'no48ksggg0k8sk4o4w08gks8'];

        $errors = $this->actingAs($operator)->postJson(route('ops.sites.store'), $payload)->assertJsonValidationErrors('site_package_id')->json('errors.site_package_id.0');
        $this->assertStringContainsString('Kurumsal (kurumsal)', $errors);
        $this->assertStringNotContainsString('gelistirici', $errors);
        $this->actingAs($operator)->postJson(route('ops.sites.store'), $payload + ['site_package_id' => 'demo'])->assertJsonValidationErrors('site_package_id');
        $this->assertSame(0, Site::query()->count());

        $this->actingAs($operator)->post(route('ops.sites.store'), $payload + ['site_package_id' => $this->package('kurumsal')->id])->assertSessionHasNoErrors();
        $site = Site::query()->where('slug', 'yeni')->firstOrFail();
        $this->assertTrue($site->agreement->isEnforced());
        $this->assertSame('kurumsal', $site->agreement->package->slug);
        // Draft: nothing to push to yet.
        Queue::assertNotPushed(PushSiteEntitlementsJob::class);

        $this->actingAs($this->user(OpsRole::SuperAdmin))
            ->post(route('ops.sites.store'), ['slug' => 'demo-site', 'domain' => 'demo.example.test', 'site_package_id' => 'demo'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame('demo', Site::query()->where('slug', 'demo-site')->firstOrFail()->agreement->package->slug);
    }

    public function test_enforced_site_cannot_turn_on_a_module_outside_its_package(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);
        $this->fakeModules([$this->module('newsletter-pro')]);

        $response = $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.modules.update', $site), ['module' => 'newsletter-pro', 'enabled' => true])
            ->assertUnprocessable()
            ->assertJsonPath('type', 'upgrade_required')
            ->assertJsonPath('modules', ['newsletter-pro'])
            ->assertJsonPath('upgrade.addons', ['Toplu Mail']);

        $this->assertStringContainsString('Kurumsal', $response->json('message'));
        $this->assertStringContainsString('Toplu Mail', $response->json('message'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        $this->assertSame('upgrade_required', AuditLog::query()->where('action', 'site.module.toggle_failed')->firstOrFail()->after['error']);
    }

    public function test_enforced_site_cannot_pull_in_an_outside_module_through_a_dependency(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);
        $package = $this->package('kurumsal');
        $package->update(['modules' => [...$package->moduleSlugs(), 'shipping']]);
        $this->fakeModules([$this->module('shipping', requires: ['commerce']), $this->module('commerce')]);

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.modules.update', $site), ['module' => 'shipping', 'enabled' => true])
            ->assertUnprocessable()->assertJsonPath('type', 'upgrade_required')->assertJsonPath('modules', ['commerce']);

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_turning_off_and_observed_or_packageless_sites_are_never_refused(): void
    {
        Queue::fake();
        $this->fakeModules([$this->module('newsletter-pro', enabled: true)]);
        $this->actingAs($this->user(OpsRole::Operator));
        $toggle = fn (Site $site, bool $on) => $this->postJson(route('ops.sites.modules.update', $site), ['module' => 'newsletter-pro', 'enabled' => $on]);

        $site = $this->site();
        $toggle($site, true)->assertOk();
        $this->agree($site);
        $toggle($site->refresh(), true)->assertOk();
        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);
        $toggle($site->refresh(), false)->assertOk();
    }

    public function test_a_module_that_is_already_on_outside_the_package_stays_idempotent(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);
        $this->fakeModules([$this->module('newsletter-pro', enabled: true), $this->module('shipping', enabled: true, requires: ['commerce']), $this->module('commerce')]);
        $this->actingAs($this->user(OpsRole::Operator));

        $this->postJson(route('ops.sites.modules.update', $site), ['module' => 'newsletter-pro', 'enabled' => true])
            ->assertOk()->assertJsonPath('changed', [])->assertJsonPath('enabled', true);
        // On, but a dependency it would switch on is off and outside the package.
        $this->postJson(route('ops.sites.modules.update', $site), ['module' => 'shipping', 'enabled' => true])
            ->assertUnprocessable()->assertJsonPath('modules', ['commerce']);
        // A dot is not part of the contract's slug pattern.
        $this->postJson(route('ops.sites.modules.update', $site), ['module' => 'shop.x', 'enabled' => true])->assertJsonPath('type', 'validation_error');
    }

    public function test_a_refusal_from_the_cms_is_passed_on(): void
    {
        $site = $this->site();
        Http::fake([self::MODULES_URL => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['ok' => true, 'modules' => [$this->module('newsletter-pro')]])
            : Http::response(['ok' => false, 'error' => 'upgrade_required', 'message' => 'Bu modül paketinizde yok.', 'modules' => ['newsletter-pro']], 422)]);

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.sites.modules.update', $site), ['module' => 'newsletter-pro', 'enabled' => true])
            ->assertUnprocessable()->assertJsonPath('type', 'upgrade_required')->assertJsonPath('message', 'Bu modül paketinizde yok.')->assertJsonPath('modules', ['newsletter-pro']);
    }

    public function test_mcp_reads_packages_agreement_and_usage_with_a_read_token(): void
    {
        Queue::fake();
        $site = $this->site(['last_health_at' => now(), 'last_health_payload' => ['ok' => true, 'usage' => ['pages' => 4]]]);
        $this->agree($site);
        $viewer = $this->user(OpsRole::Viewer);

        $this->assertCount(6, $this->mcp($viewer, 'list_site_packages', [], ['read'])['structuredContent']['packages']);
        $this->assertCount(16, $this->mcp($viewer, 'list_site_addons', [], ['read'])['structuredContent']['addons']);
        $agreement = $this->mcp($viewer, 'get_site_agreement', ['site' => 'shop'], ['read'])['structuredContent'];
        $this->assertSame('kurumsal', $agreement['agreement']['package']['slug']);
        $this->assertSame(4, $agreement['usage'][0]['used']);
        $this->assertSame(15, $this->mcp($viewer, 'get_site_usage', ['site' => 'shop'], ['read'])['structuredContent']['usage'][0]['limit']);
        $this->assertSame('kurumsal', $this->mcp($viewer, 'get_site', ['site' => 'shop'], ['read'])['structuredContent']['package']['slug']);
        $this->assertSame('token_ability', $this->mcp($viewer, 'set_site_package', ['site' => 'shop', 'package' => 'demo'], ['read'])['structuredContent']['code']);
        $this->assertSame('forbidden', $this->mcp($this->user(OpsRole::Operator), 'set_site_package', ['site' => 'shop', 'package' => 'demo'])['structuredContent']['code']);
    }

    public function test_mcp_manages_an_agreement_end_to_end(): void
    {
        $this->fakeCms();
        $site = $this->site();
        $admin = $this->user(OpsRole::SuperAdmin);
        $call = function (string $tool, array $arguments) use ($admin): array {
            $result = $this->mcp($admin, $tool, ['site' => 'shop'] + $arguments);
            $this->assertFalse($result['isError'], $tool.': '.json_encode($result['structuredContent'], JSON_UNESCAPED_UNICODE));

            return $result['structuredContent'];
        };

        $call('set_site_package', ['package' => 'kurumsal']);
        $call('add_site_addon', ['addon' => 'ek-dil', 'quantity' => 2]);
        $updated = $call('update_site_agreement', ['mode' => 'enforce', 'package_price' => 100, 'discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertSame(['Ek Dil'], $updated['agreement']['pricing']['missing']);
        $call('remove_site_addon', ['addon' => 'ek-dil']);
        $pushed = $call('push_site_entitlements', []);

        $this->assertSame('in_sync', $pushed['push']['state']);
        $this->assertSame('90.00', $pushed['agreement']['pricing']['total']);
        $this->assertSame([1, 2, 3, 4, 4], array_column($this->pushes(), 'revision'));
        $this->assertStringContainsString('kurumsal-plus', $this->mcp($admin, 'set_site_package', ['site' => 'shop', 'package' => 'yok'])['structuredContent']['errors']['site_package_id'][0]);
    }

    public function test_mcp_updates_of_packages_and_addons_keep_what_is_not_passed(): void
    {
        Queue::fake();
        $admin = $this->user(OpsRole::SuperAdmin);
        $before = $this->package('kurumsal');

        $result = $this->mcp($admin, 'update_site_package', ['package' => 'kurumsal', 'price_monthly' => 250, 'blog_post_limit' => null]);
        $this->assertFalse($result['isError'], json_encode($result['structuredContent']));
        $after = $this->package('kurumsal');
        $this->assertSame('250.00', $after->price_monthly);
        $this->assertNull($after->blog_post_limit);
        $this->assertSame($before->page_limit, $after->page_limit);
        $this->assertSame($before->moduleSlugs(), $after->moduleSlugs());

        $result = $this->mcp($admin, 'update_site_addon', ['addon' => 'ek-urun', 'name' => 'Ek 500 Ürün']);
        $this->assertFalse($result['isError'], json_encode($result['structuredContent']));
        $this->assertSame(['products' => 500, 'sellable_products' => 500], $this->addon('ek-urun')->limitSteps());

        $missing = $this->mcp($admin, 'create_site_package', ['name' => 'X', 'slug' => 'x', 'modules' => ['blog']]);
        $this->assertTrue($missing['isError']);
        $this->assertArrayHasKey('page_limit', $missing['structuredContent']['errors']);

        $created = $this->mcp($admin, 'create_site_addon', ['name' => 'Ek Form', 'slug' => 'ek-form', 'limits' => ['forms' => 5]]);
        $this->assertFalse($created['isError'], json_encode($created['structuredContent']));
        $this->assertSame(['forms' => 5], $this->addon('ek-form')->limitSteps());
    }

    public function test_mcp_create_site_says_which_packages_can_be_chosen(): void
    {
        $operator = $this->user(OpsRole::Operator);

        $options = $this->mcp($operator, 'get_setup_options', [], ['read'])['structuredContent']['site_packages'];
        $this->assertSame(['tek-sayfa', 'kurumsal', 'kurumsal-plus', 'e-ticaret'], array_column($options, 'slug'));
        $this->assertCount(6, $this->mcp($this->user(OpsRole::SuperAdmin), 'get_setup_options', [], ['read'])['structuredContent']['site_packages']);

        $result = $this->mcp($operator, 'create_site', ['slug' => 'yeni', 'name' => 'Yeni', 'domain' => 'yeni.example.test']);
        $this->assertTrue($result['isError']);
        $this->assertSame('validation_error', $result['structuredContent']['code']);
        $this->assertStringContainsString('e-ticaret', $result['structuredContent']['errors']['site_package_id'][0]);
    }

    public function test_mcp_module_refusal_names_the_upgrade(): void
    {
        Queue::fake();
        $this->agree($this->site(), 'tek-sayfa', ['mode' => 'enforce']);
        $this->fakeModules([$this->module('commerce')]);

        $result = $this->mcp($this->user(OpsRole::Operator), 'set_site_module', ['site' => 'shop', 'module' => 'commerce', 'enabled' => true]);

        $this->assertTrue($result['isError']);
        $this->assertSame('upgrade_required', $result['structuredContent']['code']);
        $this->assertSame(['E-ticaret'], $result['structuredContent']['upgrade']['packages']);
    }

    public function test_an_archived_or_draft_site_gets_no_push(): void
    {
        Queue::fake();
        $this->agree($this->site(['status' => SiteStatus::Draft]));

        Queue::assertNothingPushed();
        $this->assertSame(6, SitePackage::query()->count());
        $this->assertSame(0, McpToken::query()->count());
    }

    /**
     * @param  list<string>  $requires
     * @return array<string, mixed>
     */
    private function module(string $slug, bool $enabled = false, array $requires = []): array
    {
        return ['slug' => $slug, 'name' => $slug, 'tagline' => '', 'category' => 'commerce', 'installed' => $enabled, 'enabled' => $enabled, 'locked' => false, 'requires' => $requires];
    }

    /**
     * @param  list<array<string, mixed>>  $modules
     */
    private function fakeModules(array $modules): void
    {
        Http::fake([self::MODULES_URL => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['ok' => true, 'modules' => $modules])
            : Http::response(['ok' => true, 'module' => $request->data()['module'] ?? $request->data()['slug'] ?? '', 'enabled' => $request->data()['enabled'] ?? true, 'changed' => []])]);
    }
}
