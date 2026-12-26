<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SiteAgreementAddon;
use App\Models\SitePackageRequest;
use App\Services\SitePackages\ModuleLimits;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementPricing;
use App\Services\SitePackages\SiteAgreementRefused;
use App\Services\SitePackages\SiteEntitlements;
use App\Services\SitePackages\SitePackageRequestPlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** The three levels of the mobile app: setup fee, one level per site, module switches. */
class MobileAppAddonsTest extends SitePackageRequestTestCase
{
    private const LEVELS = ['mobil-standart', 'mobil-premium', 'mobil-native'];

    private const COLUMNS = '2026_12_26_100000_add_setup_price_and_exclusive_group_to_site_addons_table';

    private function manager(): SiteAgreementManager
    {
        return app(SiteAgreementManager::class);
    }

    /** @return array<string, mixed> */
    private function pricing(Site $site): array
    {
        return SiteAgreementPricing::for(SiteAgreement::query()->where('site_id', $site->id)->sole());
    }

    /** @return list<string> */
    private function levels(Site $site): array
    {
        return SiteAgreementAddon::query()->whereHas('agreement', fn ($query) => $query->where('site_id', $site->id))
            ->with('addon')->get()->pluck('addon.slug')->sort()->values()->all();
    }

    /** Sites may ask for the levels, as they will once the apps are ready. */
    private function offered(): void
    {
        SiteAddon::query()->whereIn('slug', self::LEVELS)->update(['is_internal' => false]);
    }

    private function migration(string $name = '2026_12_26_100100_add_mobile_app_site_addons'): Migration
    {
        return require database_path('migrations/'.$name.'.php');
    }

    public function test_the_levels_have_the_owners_prices_and_are_not_offered(): void
    {
        $facts = fn (string $slug): array => array_values($this->addon($slug)->only(['name', 'price_setup', 'price_setup_from', 'price_monthly', 'price_yearly', 'currency', 'is_internal', 'is_active']));
        $this->assertSame(['Mobil Uygulama Standart', '15000.00', false, null, '14900.00', 'TRY', true, true], $facts('mobil-standart'));
        $this->assertSame(['Mobil Uygulama Premium Native', '40000.00', false, null, '39900.00', 'TRY', true, true], $facts('mobil-premium'));
        $this->assertSame(['Tamamen Native Mobil Uygulama', '350000.00', true, null, '75000.00', 'TRY', true, true], $facts('mobil-native'));

        foreach (self::LEVELS as $slug) {
            $this->assertSame(['app-notifications', 'mobile-app'], $this->addon($slug)->moduleSlugs());
            $this->assertSame('mobil-uygulama', $this->addon($slug)->exclusive_group);
        }
        // Every other add-on stays as it was.
        $this->assertSame(0, SiteAddon::query()->whereNotIn('slug', self::LEVELS)
            ->where(fn ($query) => $query->whereNotNull('price_setup')->orWhere('price_setup_from', true)->orWhereNotNull('exclusive_group'))->count());

        $this->assertSame([], array_intersect(self::LEVELS, array_column($this->cms('GET', '/options', $this->site())->json('addons'), 'slug')));
    }

    public function test_the_migrations_can_run_again_and_down_keeps_a_level_in_use(): void
    {
        $this->addon('mobil-standart')->update(['name' => 'Elle değişti', 'price_setup' => '1.00']);
        $before = SiteAddon::query()->orderBy('slug')->get()->toArray();
        $this->migration(self::COLUMNS)->up();
        $this->migration()->up();
        $this->assertSame($before, SiteAddon::query()->orderBy('slug')->get()->toArray());

        $site = $this->site();
        $this->agree($site);
        $this->manager()->saveAddon($site, $this->addon('mobil-premium'), [], null, null);
        $this->migration()->down();
        $this->assertSame(['mobil-premium'], SiteAddon::query()->whereIn('slug', self::LEVELS)->pluck('slug')->all());

        $this->migration(self::COLUMNS)->down();
        $this->assertFalse(Schema::hasColumn('site_addons', 'price_setup') || Schema::hasColumn('site_agreement_addons', 'setup_price'));
        $this->assertSame(['mobil-premium'], $this->levels($site));
    }

    public function test_an_off_switch_reaches_the_cms_as_zero_and_an_on_switch_as_one(): void
    {
        $limits = function (string $slug): array {
            $site = $this->site(['slug' => $slug, 'primary_domain' => $slug.'.example.test']);
            $this->agree($site);
            $this->manager()->saveAddon($site, $this->addon($slug), [], null, null);
            $body = SiteEntitlements::body($site->agreement()->sole());
            $this->assertContains('mobile-app', $body['modules']['slugs']);
            $this->assertContains('app-notifications', $body['modules']['slugs']);
            $this->assertStringNotContainsString('setup', (string) json_encode($body));

            return json_decode((string) json_encode($body['module_limits']), true);
        };

        $this->assertSame(['app-notifications' => ['personal' => 0], 'mobile-app' => ['appearance' => 0]], $limits('mobil-standart'));
        $this->assertSame(['app-notifications' => ['personal' => 1], 'mobile-app' => ['appearance' => 1]], $limits('mobil-premium'));
        $this->assertSame(['app-notifications' => ['personal' => 1], 'mobile-app' => ['appearance' => 1]], $limits('mobil-native'));
    }

    public function test_a_switch_stays_zero_or_one(): void
    {
        $on = ['mobile-app' => ['appearance' => 1]];
        $this->assertSame($on, ModuleLimits::add($on, $on, 1));
        $this->assertSame(['mobile-app' => ['appearance' => 0]], ModuleLimits::add([], ['mobile-app' => ['appearance' => 0]], 1));
        // A count still adds up.
        $this->assertSame(['bot-shield' => ['crawler_keys' => 3]], ModuleLimits::add(['bot-shield' => ['crawler_keys' => 1]], ['bot-shield' => ['crawler_keys' => 1]], 2));

        $this->assertNull(ModuleLimits::problem(['app-notifications' => ['personal' => 0], 'mobile-app' => ['appearance' => 1]]));
        foreach ([2, null, true, '1'] as $value) {
            $this->assertNotNull(ModuleLimits::problem(['mobile-app' => ['appearance' => $value]]));
        }
        $addon = $this->addon('mobil-standart');
        $this->actingAs($this->user(OpsRole::SuperAdmin))->putJson(route('ops.site-addons.update', $addon), ['module_limits' => 'mobile-app.appearance = sınırsız'] + $addon->only($addon->getFillable()))
            ->assertJsonValidationErrors('module_limits');
        $this->assertSame(0, $addon->fresh()->moduleLimits()['mobile-app']['appearance']);
    }

    public function test_the_setup_fee_is_apart_from_the_yearly_total_and_its_discount(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly', 'discount_type' => 'percent', 'discount_value' => '10']);
        $this->assertNull($this->pricing($site)['setup']);
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), [], null, null);
        $revision = $site->agreement()->sole()->revision;

        $pricing = $this->pricing($site);
        $this->assertSame(['24900.00', '2490.00', '22410.00'], [$pricing['subtotal'], $pricing['discount'], $pricing['total']]);
        $this->assertSame(['TRY', '15000.00', []], [$pricing['setup']['currency'], $pricing['setup']['total'], $pricing['setup']['missing']]);

        // Agreed with this site: another amount, zero, back to the list. None of it is news for the CMS.
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), ['setup_price' => '12000.50'], null, null);
        $this->assertSame(['12000.50', '22410.00'], [$this->pricing($site)['setup']['total'], $this->pricing($site)['total']]);
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), ['setup_price' => '0'], null, null);
        $this->assertSame('0.00', $this->pricing($site)['setup']['total']);
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), ['setup_price' => null], null, null);
        $this->assertSame('15000.00', $this->pricing($site)['setup']['total']);
        $this->assertSame($revision, $site->agreement()->sole()->revision);

        // The fee is paid once, so a new period leaves it; there is no monthly price to add up.
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), ['setup_price' => '12000.50'], null, null);
        $this->agree($site, 'kurumsal', ['period' => 'monthly']);
        $pricing = $this->pricing($site);
        $this->assertSame(['12000.50', null, ['Mobil Uygulama Standart']], [$pricing['setup']['total'], $pricing['total'], $pricing['missing']]);
    }

    public function test_a_from_price_is_not_an_amount_until_one_is_agreed(): void
    {
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly', 'package_price' => '1000.00']);
        $this->manager()->saveAddon($site, $this->addon('mobil-native'), [], null, null);

        $pricing = $this->pricing($site);
        $this->assertSame([null, ['Tamamen Native Mobil Uygulama']], [$pricing['setup']['total'], $pricing['setup']['missing']]);
        $this->assertSame([null, '350000.00', true], [$pricing['setup']['lines'][0]['price'], $pricing['setup']['lines'][0]['list_price'], $pricing['setup']['lines'][0]['from']]);
        // The yearly total is complete all the same.
        $this->assertSame([true, '76000.00'], [$pricing['complete'], $pricing['total']]);

        $admin = $this->user(OpsRole::SuperAdmin);
        $this->actingAs($admin)->get(route('ops.sites.agreement.panel', $site))->assertOk()
            ->assertSee(__('site_packages.card.setup_missing', ['list' => 'Tamamen Native Mobil Uygulama']))
            ->assertSee(__('site_packages.price_from', ['price' => '350.000 TRY']))
            ->assertDontSee('site_packages.', false);
        $store = route('ops.sites.agreement.addons.store', [$site, $this->addon('mobil-native')]);
        $this->actingAs($admin)->postJson($store, ['quantity' => 1, 'setup_price' => '420000'])
            ->assertOk()->assertJsonPath('agreement.pricing.setup.total', '420000.00')->assertJsonPath('agreement.addons.0.setup_price', '420000.00');
        $this->actingAs($admin)->get(route('ops.sites.agreement.panel', $site))->assertSee('data-package-setup="420000.00"', false);
        $this->actingAs($admin)->postJson($store, ['setup_price' => -1])->assertJsonValidationErrors('setup_price');
    }

    public function test_the_panel_takes_one_level_and_one_unit(): void
    {
        $site = $this->site();
        $this->agree($site);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $add = fn (string $slug, array $body = []) => $this->postJson(route('ops.sites.agreement.addons.store', [$site, $this->addon($slug)]), $body);

        $add('mobil-standart', ['quantity' => 2])->assertUnprocessable()->assertJsonPath('message', __('site_packages.errors.addon_single', ['name' => 'Mobil Uygulama Standart']));
        $add('mobil-standart')->assertOk();
        $revision = $site->agreement()->sole()->revision;
        $add('mobil-standart', ['quantity' => 2])->assertUnprocessable();
        $add('mobil-premium')->assertUnprocessable()->assertJsonPath('message', __('site_packages.errors.addon_exclusive', ['list' => 'Mobil Uygulama Premium Native, Mobil Uygulama Standart']));
        $this->assertSame([['mobil-standart'], $revision], [$this->levels($site), $site->agreement()->sole()->revision]);

        // Saving the level again and other add-ons work as before.
        $add('mobil-standart', ['quantity' => 1, 'unit_price' => '100'])->assertOk();
        $add('ek-dil', ['quantity' => 5])->assertOk();

        // The card names the levels that cannot be chosen now.
        $this->get(route('ops.sites.agreement.panel', $site))
            ->assertSee('<option disabled>'.__('site_packages.card.addon_taken', ['name' => 'Mobil Uygulama Premium Native', 'taken' => 'Mobil Uygulama Standart']).'</option>', false);

        // Another level: the old one goes, the new one comes.
        $this->deleteJson(route('ops.sites.agreement.addons.destroy', [$site, $this->addon('mobil-standart')]))->assertOk();
        $add('mobil-premium')->assertOk();
        $this->assertSame(['ek-dil', 'mobil-premium'], $this->levels($site));
    }

    public function test_a_level_added_from_another_tab_is_seen(): void
    {
        $site = $this->site();
        $this->agree($site);
        // Both read the agreement before either wrote.
        $first = Site::query()->with('agreement.addons')->find($site->id);
        $second = Site::query()->with('agreement.addons')->find($site->id);
        $this->manager()->saveAddon($first, $this->addon('mobil-standart'), [], null, null);

        try {
            $this->manager()->saveAddon($second, $this->addon('mobil-native'), [], null, null);
            $this->fail('A second level was added.');
        } catch (SiteAgreementRefused) {
            $this->assertSame(['mobil-standart'], $this->levels($site));
        }
    }

    public function test_mcp_takes_one_level_and_a_setup_amount(): void
    {
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly']);
        $admin = $this->user(OpsRole::SuperAdmin);

        $listed = collect($this->mcp($admin, 'list_site_addons')['structuredContent']['addons'])->keyBy('slug');
        $this->assertSame(['350000.00', true, 'mobil-uygulama'], [$listed['mobil-native']['price_setup'], $listed['mobil-native']['price_setup_from'], $listed['mobil-native']['exclusive_group']]);
        $this->assertSame([null, false, null], [$listed['ek-dil']['price_setup'], $listed['ek-dil']['price_setup_from'], $listed['ek-dil']['exclusive_group']]);

        $this->assertTrue($this->mcp($admin, 'add_site_addon', ['site' => 'shop', 'addon' => 'mobil-native', 'quantity' => 3])['isError']);
        $added = $this->mcp($admin, 'add_site_addon', ['site' => 'shop', 'addon' => 'mobil-native', 'setup_price' => 400000]);
        $this->assertSame('400000.00', $added['structuredContent']['agreement']['pricing']['setup']['total']);
        $refused = $this->mcp($admin, 'add_site_addon', ['site' => 'shop', 'addon' => 'mobil-premium']);
        $this->assertTrue($refused['isError']);
        $this->assertStringContainsString('Tamamen Native Mobil Uygulama', $refused['structuredContent']['message']);
        $this->assertSame(['mobil-native'], $this->levels($site));
        $this->assertSame('400000.00', $this->mcp($admin, 'get_site_agreement', ['site' => 'shop'])['structuredContent']['agreement']['addons'][0]['setup_price']);
    }

    public function test_the_form_and_mcp_write_the_new_fields_and_keep_what_is_not_passed(): void
    {
        $admin = $this->user(OpsRole::SuperAdmin);
        $this->actingAs($admin)->get(route('ops.site-addons.edit', $this->addon('mobil-native')))->assertOk()
            ->assertSee('name="price_setup"', false)->assertSee('name="exclusive_group" value="mobil-uygulama"', false)->assertDontSee('site_packages.', false);
        $this->actingAs($admin)->get(route('ops.site-addons.index'))->assertOk()
            ->assertSee(__('site_packages.price_from', ['price' => '350.000 TRY']))->assertSee('15.000 TRY');
        // A package has no setup fee.
        $this->actingAs($admin)->get(route('ops.site-packages.edit', $this->package('kurumsal')))->assertOk()->assertDontSee('price_setup', false);

        $form = ['name' => 'Ek Dil', 'slug' => 'ek-dil', 'limits' => ['languages' => 1], 'currency' => 'TRY'];
        $save = fn (array $body) => $this->actingAs($admin)->putJson(route('ops.site-addons.update', $this->addon('ek-dil')), $body + $form);
        $save(['price_setup' => '', 'price_setup_from' => 1])->assertJsonValidationErrors('price_setup');
        $save(['price_setup' => '10.555'])->assertJsonValidationErrors('price_setup');
        $save(['exclusive_group' => 'Büyük Harf'])->assertJsonValidationErrors('exclusive_group');
        $save(['price_setup' => '500', 'price_setup_from' => 1, 'exclusive_group' => 'diller'])->assertOk()->assertJsonPath('addon.price_setup', '500.00');

        $this->assertFalse($this->mcp($admin, 'update_site_addon', ['addon' => 'ek-dil', 'price_yearly' => 900])['isError'] ?? false);
        $this->assertSame(['500.00', true, 'diller', '900.00'], array_values($this->addon('ek-dil')->only(['price_setup', 'price_setup_from', 'exclusive_group', 'price_yearly'])));
        // Emptied in the form.
        $save(['price_setup' => '', 'price_setup_from' => 0, 'exclusive_group' => ''])->assertOk();
        $this->assertSame([null, false, null], array_values($this->addon('ek-dil')->only(['price_setup', 'price_setup_from', 'exclusive_group'])));
    }

    public function test_a_group_is_refused_when_a_site_already_breaks_it(): void
    {
        $admin = $this->user(OpsRole::SuperAdmin);
        $site = $this->site();
        $this->agree($site);
        $this->manager()->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 2], null, null);
        $this->manager()->saveAddon($site, $this->addon('ek-sayfa'), [], null, null);
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), [], null, null);
        $group = fn (string $slug): array => $this->mcp($admin, 'update_site_addon', ['addon' => $slug, 'exclusive_group' => 'mobil-uygulama']);

        foreach (['ek-dil', 'ek-sayfa'] as $slug) {
            $this->assertTrue($group($slug)['isError'], $slug);
            $this->assertNull($this->addon($slug)->exclusive_group);
        }
        // No site has this one.
        $this->assertFalse($group('otocore')['isError'] ?? false);
        $this->assertSame('mobil-uygulama', $this->addon('otocore')->exclusive_group);
    }

    public function test_a_site_cannot_ask_for_two_levels_two_units_or_the_level_it_has(): void
    {
        $this->offered();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly']);
        $refused = fn (array $addons) => $this->cms('POST', '/requests', $site, $this->wish(null, $addons, 'yearly'))->assertUnprocessable()->assertJsonPath('error', 'validation_failed')->json('message');

        $this->assertSame('Mobil Uygulama Standart ile Mobil Uygulama Premium Native birlikte alınamaz. Birini seçin.', $refused(['mobil-standart' => 1, 'mobil-premium' => 1]));
        $this->assertSame('Mobil Uygulama Standart yalnız bir adet istenebilir.', $refused(['mobil-standart' => 2]));
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), [], null, null);
        $this->assertSame('Mobil Uygulama Standart sitenizde zaten var.', $refused(['mobil-standart' => 1]));
        $this->assertSame(0, SitePackageRequest::query()->count());

        $option = collect($this->cms('GET', '/options', $site)->json('addons'))->firstWhere('slug', 'mobil-native');
        $this->assertSame(['350000.00', true, 'mobil-uygulama', null, '75000.00'], [$option['price_setup'], $option['price_setup_from'], $option['exclusive_group'], $option['price_monthly'], $option['price_yearly']]);
    }

    public function test_a_request_for_another_level_waits_until_the_old_one_is_gone(): void
    {
        $this->offered();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly', 'package_price' => '1000.00']);
        $this->manager()->saveAddon($site, $this->addon('mobil-standart'), [], null, null);
        $request = $this->ask($site, null, ['mobil-premium' => 1], 'yearly');
        // The setup fee is not in the total the site was told.
        $this->assertSame('39900.00', $request->total);
        $this->assertEquals(['price' => '40000.00', 'from' => false], $request->addons[0]['setup']);
        $admin = $this->user(OpsRole::SuperAdmin);
        $approve = fn () => $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => SitePackageRequestPlan::for($request->fresh())->token()]);

        $blocker = __('site_packages.errors.addon_exclusive', ['list' => 'Mobil Uygulama Premium Native, Mobil Uygulama Standart']);
        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()->assertSee($blocker)->assertDontSee(route('ops.site-package-requests.approve', $request));
        $approve()->assertSessionHas('error', $blocker);
        $this->assertSame([['mobil-standart'], 'open'], [$this->levels($site), $request->fresh()->status]);

        $this->manager()->removeAddon($site, $this->addon('mobil-standart'), null, null);
        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()->assertSee('data-package-request-setup', false)->assertSee('40.000 TRY')->assertDontSee('site_packages.', false);
        $approve()->assertSessionHas('status');
        $this->assertSame([['mobil-premium'], '40900.00', '40000.00'], [$this->levels($site), $this->pricing($site)['total'], $this->pricing($site)['setup']['total']]);
    }

    public function test_a_setup_fee_that_changed_since_the_request_is_spelled_out(): void
    {
        $this->offered();
        $this->prices();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly']);
        $request = $this->ask($site, null, ['mobil-native' => 1, 'ek-dil' => 1], 'yearly');
        $seen = SitePackageRequestPlan::for($request->fresh())->token();
        $this->assertSame([], SitePackageRequestPlan::for($request->fresh())->priceLines());

        app()->setLocale('tr');
        $this->addon('mobil-native')->update(['price_setup' => '380000.00']);
        $plan = SitePackageRequestPlan::for($request->fresh());
        $this->assertSame(['Tamamen Native Mobil Uygulama kurulum ücreti: 350.000 TRY’den başlar → 380.000 TRY’den başlar'], $plan->priceLines());
        $this->assertNotSame($seen, $plan->token());

        // The total does not hold the fee, so the short form keeps both.
        $this->addon('ek-dil')->update(['price_yearly' => '1600.00']);
        $this->assertCount(2, SitePackageRequestPlan::for($request->fresh())->priceLines(brief: true));

        // A request from before setup fees says nothing about them.
        $request->forceFill(['addons' => array_map(static fn (array $row): array => array_diff_key($row, ['setup' => 1]), $request->addons)])->save();
        $this->assertCount(1, SitePackageRequestPlan::for($request->fresh())->priceLines(brief: true));
        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.site-package-requests.show', $request))->assertOk();
    }
}
