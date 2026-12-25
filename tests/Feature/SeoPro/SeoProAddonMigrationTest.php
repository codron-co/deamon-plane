<?php

namespace Tests\Feature\SeoPro;

use App\Models\SeoProSetting;
use App\Models\SiteAddon;
use App\Services\SitePackages\ModuleCatalog;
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
        $this->assertSame(['seo-pro' => ['ai_questions' => 10, 'credits_monthly' => 500, 'keywords' => 50, 'map_keywords' => 5]], collect($addon->moduleLimits())->map(fn (array $limits) => collect($limits)->sortKeys()->all())->all());
        $this->assertSame(['seo-plus'], ModuleCatalog::all()['seo-pro']['requires']);
        $this->assertStringNotContainsString("\u{2014}", (string) $addon->description);
    }

    public function test_the_migrations_can_run_again(): void
    {
        $this->addon('seo-pro')->update(['name' => 'Elle değişti', 'price_monthly' => '10.00']);
        SeoProSetting::query()->whereKey(1)->update(['daily_cap_usd' => 9]);
        $before = SiteAddon::query()->orderBy('slug')->get()->toArray();
        foreach (['2026_12_25_100000_create_seo_pro_tables', '2026_12_25_100100_add_seo_pro_site_addon'] as $migration) {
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
