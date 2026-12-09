<?php

namespace Tests\Feature\Themes;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Jobs\ThemeInstallJob;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Temporary hold: the CMS importer duplicates team, listing and service rows when a
 * theme's content is synced again, so only the first import and test sites may sync.
 */
class ThemeContentResyncHoldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        config()->set('ops.themes.content_resync', 'test_only');
    }

    public function test_sync_again_is_refused_on_a_customer_site_without_calling_the_cms(): void
    {
        [$site, $installation] = $this->importedInstallation('shop.example.test');

        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.sync', [$site, $installation]))
            ->assertRedirect()
            ->assertSessionHas('error', __('sites.theme_flash.resync_on_hold'));

        Http::assertNothingSent();
    }

    public function test_a_refused_deferred_sync_is_dropped_so_it_cannot_fire_later(): void
    {
        [$site, $installation] = $this->importedInstallation('shop.example.test');
        $installation->forceFill(['pending_sync_after_deploy' => true])->save();

        $this->actingAs($this->operator())->post(route('ops.sites.themes.sync', [$site, $installation]));

        $this->assertFalse($installation->fresh()->pending_sync_after_deploy);
        Http::assertNothingSent();
    }

    public function test_test_sites_may_sync_again(): void
    {
        [$site, $installation] = $this->importedInstallation('ayar.testdomain.tr');
        Http::fake(['https://ayar.testdomain.tr/internal/control/v1/themes/sync' => Http::response(['ok' => true, 'queued' => true], 200)]);

        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.sync', [$site, $installation]))
            ->assertSessionHas('status', __('sites.theme_flash.sync_requested'));

        Http::assertSentCount(1);
    }

    public function test_first_assign_imports_but_assigning_the_same_theme_again_with_sync_is_refused(): void
    {
        Bus::fake([ThemeInstallJob::class]);
        $site = $this->readySite('shop.example.test');
        $theme = Theme::factory()->publicCatalog()->create(['theme_id' => 'izyem']);

        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'izyem', 'activate' => true, 'confirmed' => true, 'sync' => true])
            ->assertSessionHas('status');
        Bus::assertDispatchedTimes(ThemeInstallJob::class, 1);

        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'izyem', 'activate' => true, 'confirmed' => true, 'sync' => true])
            ->assertSessionHas('error', __('sites.theme_flash.resync_on_hold'));
        Bus::assertDispatchedTimes(ThemeInstallJob::class, 1);

        // The first install job is still queued (faked bus): a new assign would be
        // dropped by the unique job, so it is refused instead of audited as started.
        $installation = SiteThemeInstallation::query()->where('theme_id', $theme->id)->firstOrFail();
        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'izyem', 'ref' => 'v2', 'activate' => true, 'confirmed' => true, 'sync' => false])
            ->assertSessionHas('error', __('sites.theme_flash.job_busy'));

        // Once that job finished, files only (sync off) still go through: a new ref without a content import.
        Cache::lock(UniqueLock::getKey(new ThemeInstallJob($installation->id)))->forceRelease();
        $installation->forceFill(['status' => ThemeInstallationStatus::Active])->save();
        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'izyem', 'ref' => 'v2', 'activate' => true, 'confirmed' => true, 'sync' => false])
            ->assertSessionHas('status');
        Bus::assertDispatchedTimes(ThemeInstallJob::class, 2);
        $this->assertSame('v2', $installation->fresh()->ref);
    }

    public function test_hold_off_restores_the_old_behaviour(): void
    {
        config()->set('ops.themes.content_resync', 'on');
        [$site, $installation] = $this->importedInstallation('shop.example.test');
        Http::fake(['https://shop.example.test/internal/control/v1/themes/sync' => Http::response(['ok' => true, 'queued' => true], 200)]);

        $this->actingAs($this->operator())
            ->post(route('ops.sites.themes.sync', [$site, $installation]))
            ->assertSessionHas('status', __('sites.theme_flash.sync_requested'));
    }

    /**
     * @return array{0: Site, 1: SiteThemeInstallation}
     */
    private function importedInstallation(string $host): array
    {
        $site = $this->readySite($host);
        $theme = Theme::factory()->publicCatalog()->create(['theme_id' => 'izyem']);
        $installation = SiteThemeInstallation::factory()->active()->create([
            'site_id' => $site->id,
            'theme_id' => $theme->id,
        ]);
        $site->auditLogs()->create(['action' => 'theme.assign_started', 'after' => ['theme_id' => 'izyem']]);

        return [$site, $installation];
    }

    private function readySite(string $host): Site
    {
        return Site::factory()->withSecrets()->create([
            'status' => SiteStatus::Active,
            'primary_domain' => $host,
            'agent_base_url' => 'https://'.$host,
        ]);
    }

    private function operator(): User
    {
        $operator = User::factory()->create();
        $operator->assignRole(OpsRole::Operator->value);

        return $operator;
    }
}
