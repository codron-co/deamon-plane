<?php

namespace Tests\Feature\SeoPro;

use App\Http\Controllers\Ops\SiteAddonController;
use App\Models\SeoProSetting;
use App\Models\SiteAddon;
use App\Services\SitePackages\ModuleCatalog;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteEntitlements;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SeoProAddonMigrationTest extends SeoProTestCase
{
    public function test_the_add_on_has_no_price_and_is_not_offered(): void
    {
        $addon = $this->addon('seo-pro');
        $this->assertSame(['Deamon SEO Pro', '1490.00', '14900.00', true, true], [$addon->name, $addon->price_monthly, $addon->price_yearly, $addon->is_internal, $addon->is_active]);
        $this->assertSame(['seo-plus', 'seo-pro'], $addon->moduleSlugs());
        $this->assertSame(['seo-plus' => ['history_days' => 480, 'inspections_daily' => 200], 'seo-pro' => ['ai_questions' => 10, 'credits_monthly' => 500, 'keywords' => 50, 'map_keywords' => 5]], collect($addon->moduleLimits())->map(fn (array $limits) => collect($limits)->sortKeys()->all())->all());
        $this->assertSame(['seo-plus'], ModuleCatalog::all()['seo-pro']['requires']);
        $this->assertStringNotContainsString("\u{2014}", (string) $addon->description);
    }

    public function test_the_migrations_can_run_again(): void
    {
        $this->addon('seo-pro')->update(['name' => 'Elle değişti', 'price_monthly' => '10.00']);
        SeoProSetting::query()->whereKey(1)->update(['daily_cap_usd' => 9]);
        $this->addon('seo-pro-hak-500')->update(['price_monthly' => '1.00']);
        $before = SiteAddon::query()->orderBy('slug')->get()->toArray();
        foreach (['2026_12_25_100000_create_seo_pro_tables', '2026_12_25_100100_add_seo_pro_site_addon', '2026_12_28_110000_add_pools_and_queue_to_seo_pro_tables', '2026_12_28_110100_add_seo_pro_credit_site_addons', '2026_12_28_110200_add_seo_plus_limits_to_seo_pro_site_addon'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->assertSame($before, SiteAddon::query()->orderBy('slug')->get()->toArray());
        $this->assertSame(9.0, SeoProSetting::current()->daily_cap_usd);
        $this->assertTrue(Schema::hasIndex('seo_pro_calls', 'seo_pro_calls_request_unique'));
    }

    public function test_a_table_from_before_the_cap_per_site_gets_the_column(): void
    {
        Schema::table('seo_pro_settings', fn (Blueprint $table) => $table->dropColumn('site_daily_cap_usd'));
        (require database_path('migrations/2026_12_25_100000_create_seo_pro_tables.php'))->up();
        $this->assertSame([5.0, 1.0], [SeoProSetting::current()->daily_cap_usd, SeoProSetting::current()->site_daily_cap_usd]);
    }

    public function test_only_missing_seo_plus_limits_are_added_and_taken_back(): void
    {
        $migration = require database_path('migrations/2026_12_28_110200_add_seo_plus_limits_to_seo_pro_site_addon.php');
        $limits = fn (): array => $this->addon('seo-pro')->module_limits;
        $migration->down();
        $this->assertArrayNotHasKey('seo-plus', $limits());

        // The owner's own value stays in both directions, also when it is the same as the new one.
        $site = $this->customer();
        $this->addon('seo-pro')->update(['name' => 'Elle', 'price_monthly' => '10.00', 'module_limits' => ['seo-pro' => ['credits_monthly' => null], 'seo-plus' => ['history_days' => 480]]]);
        $revision = $site->agreement()->sole()->revision;
        $migration->up();
        $this->assertEquals(['seo-pro' => ['credits_monthly' => null], 'seo-plus' => ['history_days' => 480, 'inspections_daily' => 200]], $limits());
        $this->assertSame(['Elle', '10.00'], [$this->addon('seo-pro')->name, $this->addon('seo-pro')->price_monthly]);
        // A higher revision is what the hourly reconcile sends to the site.
        $this->assertSame($revision + 1, $site->agreement()->sole()->revision);
        $migration->up();
        $this->assertSame($revision + 1, $site->agreement()->sole()->revision);
        $migration->down();
        $this->assertEquals(['seo-pro' => ['credits_monthly' => null], 'seo-plus' => ['history_days' => 480]], $limits());

        app(SiteAgreementManager::class)->removeAddon($site, $this->addon('seo-pro'), null, null);
        $this->addon('seo-pro')->delete();
        $migration->up();
        $this->assertFalse(SiteAddon::query()->where('slug', 'seo-pro')->exists());
    }

    public function test_seo_plus_and_seo_pro_together_add_their_limits(): void
    {
        $pro = $this->addon('seo-pro')->module_limits;
        $site = $this->customer();
        $this->addon('seo-pro')->update(['module_limits' => $pro]);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-plus'), [], null, null);
        // 960 days are harmless: the CMS keeps 480 at most.
        $this->assertSame(['history_days' => 960, 'inspections_daily' => 250], SiteEntitlements::forSite($site->fresh())->moduleLimits['seo-plus']);
    }

    public function test_the_credit_packs_are_hidden_and_open_no_module(): void
    {
        $packs = SiteAddon::query()->where('slug', 'like', 'seo-pro-h%')->orderBy('sort')->get();
        $this->assertSame([
            ['seo-pro-hak-500', '590.00', ['seo-pro' => ['credits_monthly' => 500]]],
            ['seo-pro-hak-2000', '1990.00', ['seo-pro' => ['credits_monthly' => 2000]]],
            ['seo-pro-hizli-150', '590.00', ['seo-pro' => ['live_credits_monthly' => 150]]],
            ['seo-pro-hizli-600', '1990.00', ['seo-pro' => ['live_credits_monthly' => 600]]],
        ], $packs->map(fn (SiteAddon $pack): array => [$pack->slug, $pack->price_monthly, $pack->moduleLimits()])->all());
        foreach ($packs as $pack) {
            $this->assertSame([null, 'TRY', true, true, []], [$pack->price_yearly, $pack->currency, $pack->is_internal, $pack->is_active, $pack->moduleSlugs()]);
            $this->assertSame(['seo-pro'], SiteAddonController::present($pack)['needs_modules']);
        }
    }

    public function test_the_credits_of_the_packs_add_up_per_pool(): void
    {
        $site = $this->customer(credits: 500, live: 0);
        $give = function (string $slug, int $quantity = 1) use ($site): void {
            app(SiteAgreementManager::class)->saveAddon($site, $this->addon($slug), ['quantity' => $quantity], null, null);
        };
        $limits = fn (): array => array_map(fn (string $pool): mixed => $this->cms('GET', '/status', $site->fresh())->assertOk()->json($pool.'.limit'), ['credits', 'live_credits']);
        $this->assertSame([500, 0], $limits());
        $give('seo-pro-hak-500', 2);
        $give('seo-pro-hak-2000');
        $this->assertSame([3500, 0], $limits());
        $give('seo-pro-hizli-150');
        $give('seo-pro-hizli-600');
        $this->assertSame([3500, 750], $limits());
        $this->addon('seo-pro')->update(['module_limits' => ['seo-pro' => ['credits_monthly' => null]]]);
        $this->assertSame([null, 750], $limits());
        $this->assertSame([], SiteEntitlements::forSite($site->fresh())->missingRequirements());
    }

    public function test_a_pack_without_seo_pro_opens_nothing_and_is_pointed_out(): void
    {
        $this->configure();
        $site = $this->customer();
        $manager = app(SiteAgreementManager::class);
        $manager->removeAddon($site, $this->addon('seo-pro'), null, null);
        $manager->saveAddon($site, $this->addon('seo-pro-hizli-150'), [], null, null);
        $this->assertSame(['seo-pro' => ['SEO Pro Hızlı Hak 150']], SiteEntitlements::forSite($site->fresh())->missingRequirements());
        $this->assertError($this->rank($site->fresh()), 403, 'addon_required');
    }

    public function test_down_keeps_an_add_on_in_use(): void
    {
        $migration = require database_path('migrations/2026_12_25_100100_add_seo_pro_site_addon.php');
        $migration->down();
        $this->assertFalse(SiteAddon::query()->where('slug', 'seo-pro')->exists());
        $migration->up();
        $site = $this->customer();
        $migration->down();
        $this->assertTrue(SiteEntitlements::forSite($site)->allowsModule('seo-pro'));
        $this->assertSame([], SiteEntitlements::forSite($site)->missingRequirements());
    }
}
