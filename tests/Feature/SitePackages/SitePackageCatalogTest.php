<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Jobs\PushSiteEntitlementsJob;
use App\Models\AuditLog;
use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Services\SitePackages\ModuleCatalog;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteLimits;
use Illuminate\Support\Facades\Queue;

class SitePackageCatalogTest extends SitePackageTestCase
{
    public function test_migration_seeds_the_tiers_with_every_price_empty(): void
    {
        $this->assertSame(
            ['tek-sayfa', 'kurumsal', 'kurumsal-plus', 'e-ticaret', 'gelistirici', 'demo'],
            SitePackage::query()->orderBy('sort')->pluck('slug')->all(),
        );
        $this->assertSame(25, SiteAddon::query()->count());
        $this->assertSame(0, SitePackage::query()->where(fn ($query) => $query->whereNotNull('price_monthly')->orWhereNotNull('price_yearly'))->count());
        // Only the SEO and mobile app add-ons came with prices, in their own migrations.
        $this->assertSame(['seo-plus', 'seo-pro', 'mobil-standart', 'mobil-premium', 'mobil-native', 'seo-pro-hak-500', 'seo-pro-hak-2000', 'seo-pro-hizli-150', 'seo-pro-hizli-600'], SiteAddon::query()->where(fn ($query) => $query->whereNotNull('price_monthly')->orWhereNotNull('price_yearly'))->orderBy('sort')->pluck('slug')->all());

        $limits = fn (string $slug): array => array_values($this->package($slug)->limits());
        $this->assertSame([1, 1, 0, 0, 0, 1, 1, 1024], $limits('tek-sayfa'));
        $this->assertSame([15, 3, 100, 0, 100, 5, 3, 5120], $limits('kurumsal'));
        $this->assertSame([50, 5, 1000, 0, null, 20, 10, 20480], $limits('kurumsal-plus'));
        $this->assertSame([50, 5, 5000, 5000, null, 20, 10, 51200], $limits('e-ticaret'));

        foreach (['gelistirici', 'demo'] as $slug) {
            $this->assertTrue($this->package($slug)->all_modules);
            $this->assertTrue($this->package($slug)->is_internal);
            $this->assertSame(array_fill(0, 8, null), $limits($slug));
        }
    }

    public function test_seeding_never_touches_a_filled_table(): void
    {
        SitePackage::query()->where('slug', '!=', 'kurumsal')->delete();
        $this->package('kurumsal')->update(['name' => 'Elle değişti']);

        $migration = require database_path('migrations/2026_12_12_100000_create_site_packages_tables.php');
        foreach (['seedPackages', 'seedAddons'] as $method) {
            (new \ReflectionMethod($migration, $method))->invoke($migration);
        }

        $this->assertSame(['Elle değişti'], SitePackage::query()->pluck('name')->all());
        $this->assertSame(25, SiteAddon::query()->count());
    }

    public function test_customer_packages_contain_the_infrastructure_and_their_own_dependencies(): void
    {
        $base = [
            'team-users', 'multilingual', 'search-integrations', 'schema', 'robots-txt', 'site-health', 'optimization', 'comail',
            'hostinger-mail', 'security-alerts', 'bot-shield', 'contact-forms', 'media', 'whatsapp-widget', 'contact-widget',
        ];
        $known = ModuleCatalog::all();

        foreach (['tek-sayfa', 'kurumsal', 'kurumsal-plus', 'e-ticaret'] as $slug) {
            $modules = $this->package($slug)->moduleSlugs();
            $this->assertSame([], array_diff($base, $modules), $slug);
            $this->assertSame([], array_diff($modules, array_keys($known)), $slug);
            $this->assertSame([], ModuleCatalog::missingRequirements($modules), $slug);
        }

        foreach (SiteAddon::query()->get() as $addon) {
            $this->assertSame([], array_diff($addon->moduleSlugs(), array_keys($known)), $addon->slug);
            // What an add-on needs from the package is there in E-ticaret.
            $this->assertSame([], ModuleCatalog::missingRequirements([...$this->package('e-ticaret')->moduleSlugs(), ...$addon->moduleSlugs()]), $addon->slug);
        }
    }

    public function test_everybody_reads_and_only_the_super_admin_writes(): void
    {
        $package = $this->package('kurumsal');
        $addon = $this->addon('ek-dil');

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('ops.site-packages.index'))->assertOk()->assertSee('Kurumsal+')->assertDontSee(route('ops.site-packages.create'), false);
            $this->actingAs($user)->get(route('ops.site-addons.index'))->assertOk()->assertSee('Ek Dil');
            $this->actingAs($user)->get(route('ops.site-packages.edit', $package))->assertOk()->assertDontSee(__('ops.actions.save_changes'));
            $this->actingAs($user)->get(route('ops.site-addons.edit', $addon))->assertOk()->assertDontSee(__('ops.actions.save_changes'));
            $this->actingAs($user)->get(route('ops.site-packages.create'))->assertForbidden();
            $this->actingAs($user)->get(route('ops.site-addons.create'))->assertForbidden();
            $this->actingAs($user)->postJson(route('ops.site-packages.store'), $this->packagePayload())->assertForbidden();
            $this->actingAs($user)->putJson(route('ops.site-packages.update', $package), $this->packagePayload())->assertForbidden();
            $this->actingAs($user)->deleteJson(route('ops.site-packages.destroy', $package))->assertForbidden();
            $this->actingAs($user)->postJson(route('ops.site-addons.store'), $this->addonPayload())->assertForbidden();
            $this->actingAs($user)->putJson(route('ops.site-addons.update', $addon), $this->addonPayload())->assertForbidden();
            $this->actingAs($user)->deleteJson(route('ops.site-addons.destroy', $addon))->assertForbidden();
        }

        $admin = $this->user(OpsRole::SuperAdmin);
        foreach ([route('ops.site-packages.create'), route('ops.site-packages.edit', $package), route('ops.site-addons.create'), route('ops.site-addons.edit', $addon)] as $url) {
            $this->actingAs($admin)->get($url)->assertOk()->assertDontSee('site_packages.', false);
        }
        $this->get(route('ops.site-packages.index'))->assertOk();
    }

    public function test_an_internal_addon_is_marked_and_can_be_opened_to_sites(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        // Sector add-ons (OtoCore, Adana TB) are sold to every site of that sector.
        $this->assertFalse($this->addon('adana-tb-fiyatlari')->is_internal);
        $addon = $this->addon('otocore');
        $this->assertFalse($addon->is_internal);
        $this->assertSame('Tamirciler için OtoCore servis yazılımı bağlantısı.', $addon->description);
        $addon->update(['is_internal' => true]);

        $this->get(route('ops.site-addons.index'))->assertOk()->assertSee(__('site_packages.addon_internal'));
        // A save that does not mention the flag keeps it.
        $fields = ['name' => $addon->name, 'slug' => $addon->slug, 'modules' => $addon->modules, 'currency' => 'TRY'];
        $this->put(route('ops.site-addons.update', $addon), $fields)->assertSessionHasNoErrors();
        $this->assertTrue($addon->refresh()->is_internal);
        $this->put(route('ops.site-addons.update', $addon), $fields + ['is_internal' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($addon->refresh()->is_internal);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('ops.site-packages.index'))->assertRedirect();
        $this->getJson(route('ops.sites.agreement.show', $this->site()))->assertUnauthorized();
    }

    public function test_super_admin_creates_a_package_and_an_addon_with_an_audit_trail(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        $this->postJson(route('ops.site-packages.store'), $this->packagePayload())
            ->assertOk()
            ->assertJsonPath('package.limits.pages', 5)
            ->assertJsonPath('package.limits.products', null)
            ->assertJsonPath('package.price_monthly', null)
            ->assertJsonPath('package.modules', ['blog', 'custom-module', 'pages']);
        $this->postJson(route('ops.site-addons.store'), $this->addonPayload())
            ->assertOk()
            ->assertJsonPath('addon.limits', ['forms' => 2])
            ->assertJsonPath('addon.price_monthly', '10.50');

        $this->assertSame(1, AuditLog::query()->where('action', 'site_package.created')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'site_addon.created')->count());
    }

    public function test_a_package_limit_left_out_is_an_error_not_unlimited(): void
    {
        $payload = $this->packagePayload();
        unset($payload['page_limit']);

        $this->actingAs($this->user(OpsRole::SuperAdmin))
            ->postJson(route('ops.site-packages.store'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page_limit');
    }

    public function test_invalid_items_are_refused(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        $this->postJson(route('ops.site-packages.store'), $this->packagePayload(['slug' => 'kurumsal']))->assertJsonValidationErrors('slug');
        $this->postJson(route('ops.site-packages.store'), $this->packagePayload(['page_limit' => -1]))->assertJsonValidationErrors('page_limit');
        $this->postJson(route('ops.site-packages.store'), $this->packagePayload(['price_monthly' => '10.555']))->assertJsonValidationErrors('price_monthly');
        $this->postJson(route('ops.site-packages.store'), $this->packagePayload(['modules' => ['<b>']]))->assertJsonValidationErrors('modules.0');
        $this->postJson(route('ops.site-addons.store'), $this->addonPayload(['limits' => ['unknown' => 1]]))->assertJsonValidationErrors('limits');
        // An add-on that adds nothing.
        $this->postJson(route('ops.site-addons.store'), $this->addonPayload(['modules' => [], 'limits' => ['forms' => 0]]))->assertJsonValidationErrors('modules');
    }

    public function test_used_items_cannot_be_deleted_but_unused_ones_can(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), [], null, null);
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        $this->deleteJson(route('ops.site-packages.destroy', $this->package('kurumsal')))->assertUnprocessable()->assertJsonPath('message', __('site_packages.errors.package_in_use'));
        $this->deleteJson(route('ops.site-addons.destroy', $this->addon('ek-dil')))->assertUnprocessable()->assertJsonPath('message', __('site_packages.errors.addon_in_use'));
        $this->assertNotNull($this->package('kurumsal'));

        $this->deleteJson(route('ops.site-packages.destroy', $this->package('demo')))->assertOk();
        $this->deleteJson(route('ops.site-addons.destroy', $this->addon('ek-sayfa')))->assertOk();
        $this->assertFalse(SitePackage::query()->where('slug', 'demo')->exists());
        $this->assertSame(1, AuditLog::query()->where('action', 'site_package.deleted')->count());
    }

    public function test_changing_limits_or_modules_bumps_and_pushes_only_the_sites_that_use_them(): void
    {
        Queue::fake();
        $uses = $this->site();
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $none = $this->site(['slug' => 'none', 'primary_domain' => 'none.example.test']);
        $this->agree($uses);
        $this->agree($other, 'kurumsal-plus');
        Queue::fake();
        $package = $this->package('kurumsal');
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        $this->putJson(route('ops.site-packages.update', $package), $this->currentPayload($package, ['page_limit' => 20]))->assertOk();

        $this->assertSame(2, $uses->agreement()->value('revision'));
        $this->assertSame(1, $other->agreement()->value('revision'));
        $this->assertNull($none->agreement()->first());
        Queue::assertPushed(PushSiteEntitlementsJob::class, 1);
        Queue::assertPushed(PushSiteEntitlementsJob::class, fn ($job): bool => $job->siteId === $uses->id);
    }

    public function test_unlimited_and_zero_are_different_limits(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'gelistirici');
        $package = $this->package('gelistirici');
        $manager = app(SiteAgreementManager::class);

        $package->page_limit = 0;
        $this->assertSame(1, $manager->saveCatalogItem($package));
        $package->page_limit = null;
        $this->assertSame(1, $manager->saveCatalogItem($package));
        $this->assertSame(3, $site->agreement()->value('revision'));
    }

    public function test_prices_and_the_same_steps_in_another_order_wake_up_no_site(): void
    {
        $site = $this->site();
        Queue::fake();
        $this->agree($site);
        $manager = app(SiteAgreementManager::class);
        $manager->saveAddon($site, $this->addon('ek-urun'), [], null, null);
        $revision = $site->agreement()->value('revision');
        Queue::fake();

        $package = $this->package('kurumsal');
        $package->price_monthly = '100.00';
        $this->assertSame(0, $manager->saveCatalogItem($package));

        $addon = $this->addon('ek-urun');
        $addon->limits = ['sellable_products' => 500, 'products' => 500];
        $this->assertSame(0, $manager->saveCatalogItem($addon));

        $this->assertSame($revision, $site->agreement()->value('revision'));
        Queue::assertNothingPushed();
    }

    public function test_pushes_for_many_sites_are_spaced_out(): void
    {
        config(['ops.entitlements.push_spacing_seconds' => 2]);
        Queue::fake();
        foreach (range(1, 3) as $index) {
            $this->agree($this->site(['slug' => "s{$index}", 'primary_domain' => "s{$index}.example.test"]));
        }
        Queue::fake();
        $this->freezeTime();

        $package = $this->package('kurumsal');
        $package->page_limit = 16;
        $this->assertSame(3, app(SiteAgreementManager::class)->saveCatalogItem($package));

        $delays = Queue::pushed(PushSiteEntitlementsJob::class)
            ->map(fn ($job): int => $job->delay === null ? 0 : (int) now()->diffInSeconds($job->delay))->sort()->values()->all();
        $this->assertSame([0, 2, 4], $delays);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function currentPayload(SitePackage $package, array $overrides): array
    {
        return $overrides + $package->only($package->getFillable());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function packagePayload(array $overrides = []): array
    {
        return $overrides + ['page_limit' => 5] + array_fill_keys(array_values(SiteLimits::COLUMNS), null) + [
            'name' => 'Deneme',
            'slug' => 'deneme',
            'modules' => ['pages', 'blog'],
            'extra_modules' => 'custom-module, blog',
            'currency' => 'try',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function addonPayload(array $overrides = []): array
    {
        return $overrides + ['name' => 'Ek Form', 'slug' => 'ek-form', 'modules' => [], 'limits' => ['forms' => 2, 'pages' => null], 'price_monthly' => '10.50', 'currency' => 'TRY'];
    }
}
