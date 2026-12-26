<?php

namespace Tests\Feature\SearchConsole;

use App\Models\SiteAddon;
use App\Services\SitePackages\ModuleCatalog;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteEntitlements;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\SitePackages\SitePackageTestCase;

class SeoPlusAddonMigrationTest extends SitePackageTestCase
{
    public function test_the_add_on_has_the_owners_prices_and_is_not_offered_yet(): void
    {
        $addon = $this->addon('seo-plus');

        $this->assertSame(['Deamon SEO+', '490.00', '4900.00', 'TRY', true, true], [$addon->name, $addon->price_monthly, $addon->price_yearly, $addon->currency, $addon->is_internal, $addon->is_active]);
        $this->assertSame(['seo-plus'], $addon->moduleSlugs());
        $this->assertSame([], $addon->limitSteps());
        $this->assertSame(['seo-plus' => ['history_days' => 480, 'inspections_daily' => 50]], $addon->moduleLimits());
        $this->assertArrayHasKey('seo-plus', ModuleCatalog::all());
        $this->assertStringEndsWith('Fiyat KDV hariç.', (string) $addon->description);
        $this->assertStringNotContainsString("\u{2014}", (string) $addon->description);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->addon('seo-plus')->update(['name' => 'Elle değişti', 'price_monthly' => '10.00', 'is_internal' => false]);
        $before = SiteAddon::query()->orderBy('slug')->get()->toArray();

        $this->migration()->up();

        $this->assertSame($before, SiteAddon::query()->orderBy('slug')->get()->toArray());
    }

    public function test_down_removes_only_an_unused_add_on(): void
    {
        Queue::fake();
        $this->migration()->down();
        $this->assertSame(20, SiteAddon::query()->count());

        $this->migration()->up();
        $site = $this->site();
        $this->agree($site);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-plus'), [], null, null);
        $this->migration()->down();

        $this->assertSame(21, SiteAddon::query()->count());
        $this->assertTrue(SiteEntitlements::forSite($site->fresh())->allowsModule('seo-plus'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_23_100100_add_seo_plus_site_addon.php');
    }
}
