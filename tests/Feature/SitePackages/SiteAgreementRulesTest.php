<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Jobs\PushSiteEntitlementsJob;
use App\Models\AuditLog;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\SitePackages\ModuleLimits;
use App\Services\SitePackages\Money;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementPricing;
use App\Services\SitePackages\SiteEntitlements;
use App\Services\SitePackages\SiteEntitlementsAgent;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/** Module limits, what a change of terms resets, locks, push failures and input bounds. */
class SiteAgreementRulesTest extends SitePackageTestCase
{
    public function test_module_limits_are_merged_like_the_other_limits(): void
    {
        Queue::fake();
        $this->package('kurumsal')->update(['module_limits' => ['bot-shield' => ['crawler_keys' => 2, 'crawler_daily' => null]]]);
        $this->addon('ek-dil')->update(['module_limits' => ['bot-shield' => ['crawler_keys' => 3, 'crawler_daily' => 100, 'crawler_rpm' => 60], 'mail' => ['lists' => 1]]]);
        $this->addon('ek-sayfa')->update(['module_limits' => ['mail' => ['lists' => null]]]);
        $site = $this->site();
        $this->agree($site);
        $manager = app(SiteAgreementManager::class);
        $manager->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 2], null, null);

        $this->assertSame(
            ['bot-shield' => ['crawler_daily' => null, 'crawler_keys' => 8, 'crawler_rpm' => 120], 'mail' => ['lists' => 2]],
            SiteEntitlements::forSite($site->refresh())->moduleLimits,
        );

        $manager->saveAddon($site, $this->addon('ek-sayfa'), [], null, null);
        $this->assertNull(SiteEntitlements::forSite($site->refresh())->moduleLimits['mail']['lists']);
    }

    public function test_module_limits_are_in_the_body_only_when_there_are_any(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $json = fn (): string => ControlPlaneAgentContract::encodeJson(SiteEntitlements::body($site->agreement()->firstOrFail()));
        $this->assertStringNotContainsString('module_limits', $json());

        $package = $this->package('kurumsal');
        $package->module_limits = ['bot-shield' => ['crawler_keys' => 2, 'crawler_daily' => null]];
        $this->assertSame(1, app(SiteAgreementManager::class)->saveCatalogItem($package));

        $this->assertStringContainsString('"module_limits":{"bot-shield":{"crawler_daily":null,"crawler_keys":2}}', $json());
        $this->actingAs($this->user(OpsRole::Viewer))->getJson(route('ops.sites.agreement.show', $site))
            ->assertJsonPath('entitlements.module_limits.bot-shield.crawler_keys', 2);
    }

    public function test_a_change_of_module_limits_raises_the_revision_and_null_is_not_zero(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $manager = app(SiteAgreementManager::class);
        $save = function (?array $limits) use ($manager): int {
            $package = $this->package('kurumsal');
            $package->module_limits = $limits;

            return $manager->saveCatalogItem($package);
        };

        $this->assertSame(1, $save(['a' => ['x' => 0, 'y' => 1], 'b' => ['z' => 5]]));
        $this->assertSame(0, $save(['b' => ['z' => 5], 'a' => ['y' => 1, 'x' => 0]]));
        $this->assertSame(1, $save(['a' => ['x' => null, 'y' => 1], 'b' => ['z' => 5]]));
        $this->assertSame(1, $save(null));
        $this->assertSame(4, $site->agreement()->value('revision'));
        Queue::assertPushed(PushSiteEntitlementsJob::class);
    }

    public function test_the_form_reads_and_writes_module_limits_as_lines(): void
    {
        Queue::fake();
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $package = $this->package('kurumsal');
        $url = route('ops.site-packages.update', $package);
        $payload = fn (mixed $limits): array => ['module_limits' => $limits] + $package->only($package->getFillable());

        $this->get(route('ops.site-packages.edit', $package))->assertOk()
            ->assertSee('<details class="site-package-advanced" data-module-limits >', false)->assertSee('name="module_limits"', false);

        $this->putJson($url, $payload("bot-shield.crawler_keys = 2\n\n  bot-shield.crawler_daily=Sınırsız \r\nmail.lists = 0"))->assertOk()
            ->assertJsonPath('package.module_limits', ['bot-shield' => ['crawler_daily' => null, 'crawler_keys' => 2], 'mail' => ['lists' => 0]]);
        $stored = $this->package('kurumsal')->moduleLimits();
        $this->assertSame($stored, ModuleLimits::parse(ModuleLimits::format($stored))['limits']);
        $this->get(route('ops.site-packages.edit', $package))->assertSee('bot-shield.crawler_keys = 2');

        foreach (['bot-shield crawler = 2', 'bot-shield.crawler_keys = -1', 'bot-shield.crawler_keys = çok', "a.x = 1\na.x = 2", 'Bot.x = 1', 'a.X = 1', 'a.x = 999999999999', 'a.b.c = 1'] as $bad) {
            $this->putJson($url, $payload($bad))->assertJsonValidationErrors('module_limits');
        }
        $this->assertSame($stored, $this->package('kurumsal')->moduleLimits());

        // Not sent: kept. Emptied: gone.
        $this->putJson($url, array_diff_key($payload(null), ['module_limits' => 1]))->assertOk();
        $this->assertSame($stored, $this->package('kurumsal')->moduleLimits());
        $this->putJson($url, $payload(''))->assertOk();
        $this->assertNull($this->package('kurumsal')->module_limits);

        // An add-on that only raises a module limit adds something.
        $this->postJson(route('ops.site-addons.store'), ['name' => 'Tarayıcı', 'slug' => 'ek_tarayici', 'currency' => 'TRY', 'module_limits' => 'bot-shield.crawler_keys = 1'])
            ->assertOk()->assertJsonPath('addon.module_limits.bot-shield.crawler_keys', 1);
    }

    public function test_mcp_takes_module_limits_and_keeps_them_when_they_are_not_passed(): void
    {
        Queue::fake();
        $admin = $this->user(OpsRole::SuperAdmin);
        $limits = ['bot-shield' => ['crawler_daily' => null, 'crawler_keys' => 2]];

        $result = $this->mcp($admin, 'update_site_package', ['package' => 'kurumsal', 'module_limits' => $limits]);
        $this->assertFalse($result['isError'], json_encode($result['structuredContent']));
        $this->assertFalse($this->mcp($admin, 'update_site_package', ['package' => 'kurumsal', 'sort' => 21])['isError']);
        $this->assertSame($limits, $this->package('kurumsal')->moduleLimits());

        foreach ([['bot.shield' => ['x' => 1]], ['mail' => ['Lists' => 1]], ['mail' => ['lists' => -1]], ['mail' => ['lists' => '3']], ['mail' => 3]] as $bad) {
            $this->assertTrue($this->mcp($admin, 'update_site_addon', ['addon' => 'ek-dil', 'module_limits' => $bad])['isError'], json_encode($bad));
        }
        $this->assertTrue($this->mcp($admin, 'update_site_addon', ['addon' => 'ek-dil', 'module_limits' => ['mail' => array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 51)), 1)]])['isError']);
        $this->assertNull($this->addon('ek-dil')->module_limits);

        $this->mcp($admin, 'update_site_package', ['package' => 'kurumsal', 'module_limits' => (object) []]);
        $this->assertNull($this->package('kurumsal')->module_limits);
    }

    public function test_a_new_period_puts_special_prices_back_to_the_list_price(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['package_price' => '900.00', 'discount_type' => 'fixed', 'discount_value' => '50']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 2, 'unit_price' => '40'], null, null);
        $this->actingAs($this->user(OpsRole::SuperAdmin));

        // The form sends the values it showed.
        $response = $this->postJson(route('ops.sites.agreement.store', $site), [
            'site_package_id' => 'kurumsal', 'period' => 'yearly', 'package_price' => '900', 'discount_type' => 'fixed', 'discount_value' => '50.00',
        ])->assertOk()
            ->assertJsonPath('agreement.package_price', null)
            ->assertJsonPath('agreement.discount_type', 'none')
            ->assertJsonPath('agreement.discount_value', null)
            ->assertJsonPath('agreement.addons.0.unit_price', null)
            ->assertJsonPath('agreement.addons.0.quantity', 2)
            ->assertJsonPath('reset_to_list_price.2', ['field' => 'unit_price', 'addon' => 'Ek Dil', 'value' => '40.00']);

        foreach (['900,00', '50,00', 'Ek Dil', '40,00', __('site_packages.reset_fields.package_price')] as $part) {
            $this->assertStringContainsString($part, $response->json('message'));
        }
        $audit = AuditLog::query()->where('action', 'site.agreement.updated')->latest('id')->firstOrFail();
        $this->assertSame(['package_price', 'discount_value', 'unit_price'], array_column($audit->after['reset_to_list_price'], 'field'));
        $this->assertSame('40.00', $audit->before['addons'][0]['unit_price']);
        $this->assertNull($audit->after['addons'][0]['unit_price']);
        // Nothing the CMS gets has changed.
        $this->assertSame(2, $site->agreement()->value('revision'));
    }

    public function test_a_new_package_resets_the_package_price_but_not_addon_prices_or_a_percentage(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['package_price' => '900.00', 'discount_type' => 'percent', 'discount_value' => '12.5']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['unit_price' => '40'], null, null);

        $agreement = $this->agree($site, 'kurumsal-plus');

        $this->assertNull($agreement->package_price);
        $this->assertSame(['percent', '12.50'], [$agreement->discount_type, $agreement->discount_value]);
        $this->assertSame('40.00', $agreement->addons()->value('unit_price'));
        $this->assertSame([['field' => 'package_price', 'value' => '900.00']], $agreement->resetPrices);
    }

    public function test_a_new_value_in_the_same_request_wins_and_other_changes_reset_nothing(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['package_price' => '900.00', 'discount_type' => 'fixed', 'discount_value' => '50']);

        $agreement = $this->agree($site, 'kurumsal', ['mode' => 'enforce', 'period' => 'monthly', 'package_price' => 900]);
        $this->assertSame(['900.00', '50.00', []], [$agreement->package_price, $agreement->discount_value, $agreement->resetPrices]);

        $agreement = $this->agree($site, 'kurumsal', ['period' => 'yearly', 'package_price' => 9000.5, 'discount_type' => 'fixed', 'discount_value' => 500]);
        $this->assertSame(['9000.50', '500.00', []], [$agreement->package_price, $agreement->discount_value, $agreement->resetPrices]);

        $result = $this->mcp($this->user(OpsRole::SuperAdmin), 'update_site_agreement', ['site' => 'shop', 'period' => 'monthly'])['structuredContent'];
        $this->assertNull($result['agreement']['package_price']);
        $this->assertSame('none', $result['agreement']['discount_type']);
        $this->assertSame(['package_price', 'discount_value'], array_column($result['reset_to_list_price'], 'field'));
    }

    public function test_writes_lock_the_site_then_the_item_then_the_agreement(): void
    {
        Queue::fake();
        $site = $this->site();
        $manager = app(SiteAgreementManager::class);
        $plus = $this->package('kurumsal-plus');
        $addon = $this->addon('ek-dil');
        $order = function (callable $write): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $write();
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql): ?string => preg_match('/^select .*? from "(sites|site_packages|site_addons|site_agreements)"/', $sql, $match) === 1 ? $match[1] : null)
                ->filter()->unique()->values()->all();
        };

        $this->assertSame(['sites', 'site_packages', 'site_agreements'], array_slice($order(fn () => $manager->save($site, $plus, [], null, null)), 0, 3));
        $this->assertSame(['sites', 'site_agreements'], array_slice($order(fn () => $manager->save($site, null, ['mode' => 'enforce'], null, null)), 0, 2));
        $this->assertSame(['sites', 'site_addons', 'site_agreements'], array_slice($order(fn () => $manager->saveAddon($site, $addon, [], null, null)), 0, 3));
        $this->assertSame(['sites', 'site_agreements'], array_slice($order(fn () => $manager->removeAddon($site, $addon, null, null)), 0, 2));
        $this->assertSame(['sites', 'site_agreements'], array_slice($order(fn () => $manager->clear($site, null, null)), 0, 2));

        // A catalog edit starts at the item and reads sites only after its transaction (for the push).
        $this->agree($site, 'kurumsal-plus');
        $plus->page_limit = 60;
        $this->assertSame(['site_packages', 'site_agreements'], array_slice($order(fn () => $manager->saveCatalogItem($plus)), 0, 2));
    }

    public function test_a_first_assignment_of_a_site_that_is_gone_is_refused(): void
    {
        Queue::fake();
        $site = $this->site();
        $site->forceDelete();

        $this->expectException(ModelNotFoundException::class);
        $this->agree($site);
    }

    /**
     * @param  array<string, mixed>  $health
     */
    #[DataProvider('notFoundAnswers')]
    public function test_a_404_is_unsupported_only_when_an_older_cms_says_so(int $status, string $body, array $health, ?int $pushed, string $error): void
    {
        Queue::fake();
        $site = $this->site($health === [] ? [] : ['last_health_at' => now(), 'last_health_payload' => $health]);
        $this->agree($site)->forceFill(['pushed_revision' => $pushed])->save();
        Http::fake([self::ENTITLEMENTS_URL => Http::response($body, $status)]);
        $job = new PushSiteEntitlementsJob($site->id, ignoreCapability: true);

        if ($error === 'unsupported') {
            $job->handle(app(SiteEntitlementsAgent::class));
        } else {
            $this->assertThrows(fn () => $job->handle(app(SiteEntitlementsAgent::class)), \RuntimeException::class);
        }

        $this->assertSame($error, $site->agreement()->value('push_error'));
        $this->assertSame($error === 'unsupported' ? SiteAgreement::PUSH_UNSUPPORTED : SiteAgreement::PUSH_FAILED, $site->agreement()->firstOrFail()->pushState());
    }

    /**
     * @return array<string, array{int, string, array<string, mixed>, int|null, string}>
     */
    public static function notFoundAnswers(): array
    {
        $knows = ['ok' => true, 'deamon_version' => '9.9.9', 'entitlements' => ['assigned' => false, 'revision' => 0]];

        return [
            'older CMS, 404' => [404, '{"message":"Not Found"}', [], null, 'unsupported'],
            'older CMS, 405' => [405, '{"message":"Method Not Allowed"}', ['ok' => true, 'deamon_version' => '1.2.0'], null, 'unsupported'],
            'health said it knows packages' => [404, '{"message":"Not Found"}', $knows, null, 'http_404'],
            'it accepted a package before' => [405, '{"message":"Method Not Allowed"}', [], 1, 'http_405'],
            'a proxy answered' => [404, '404 page not found', [], null, 'http_404'],
        ];
    }

    public function test_the_start_alone_is_checked_against_the_stored_end(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['starts_at' => '2026-05-01', 'ends_at' => '2026-12-31']);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $put = fn (array $body) => $this->putJson(route('ops.sites.agreement.update', $site), $body);

        $put(['starts_at' => '2027-01-01'])->assertJsonValidationErrors(['starts_at' => __('site_packages.errors.dates_order')]);
        $this->assertSame('2026-05-01', $site->agreement()->firstOrFail()->starts_at->toDateString());
        $put(['starts_at' => '2026-12-31'])->assertOk();
        $put(['starts_at' => '2027-01-01', 'ends_at' => '2027-12-31'])->assertOk();
        $put(['starts_at' => '2028-01-01', 'ends_at' => null])->assertOk();

        // A new agreement starts today unless told otherwise.
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->postJson(route('ops.sites.agreement.store', $other), ['site_package_id' => 'kurumsal', 'ends_at' => now()->subDay()->toDateString()])
            ->assertJsonValidationErrors('ends_at');
    }

    public function test_an_item_attached_in_the_meantime_is_not_deleted_and_leaves_no_audit_row(): void
    {
        Queue::fake();
        $site = $this->site();
        $manager = app(SiteAgreementManager::class);
        $stale = $this->package('kurumsal')->loadCount('agreements');
        $staleAddon = $this->addon('ek-dil');
        $this->agree($site);
        $manager->saveAddon($site, $this->addon('ek-dil'), [], null, null);

        $this->assertFalse($manager->deleteCatalogItem($stale, null, null));
        $this->assertFalse($manager->deleteCatalogItem($staleAddon, null, null));
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['site_package.deleted', 'site_addon.deleted'])->count());

        // A delete that fails takes its audit row with it.
        SitePackage::deleting(fn () => throw new \RuntimeException('stop'));
        try {
            $manager->deleteCatalogItem($this->package('demo'), null, null);
            $this->fail('The delete has to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('stop', $exception->getMessage());
        } finally {
            SitePackage::flushEventListeners();
        }
        $this->assertSame(0, AuditLog::query()->where('action', 'site_package.deleted')->count());
        $this->assertTrue(SitePackage::query()->where('slug', 'demo')->exists());

        // Already gone: nothing to delete twice.
        $demo = $this->package('demo');
        $this->assertTrue($manager->deleteCatalogItem($demo, null, null));
        $this->expectException(ModelNotFoundException::class);
        $manager->deleteCatalogItem($demo, null, null);
    }

    public function test_amounts_are_bounded_and_a_huge_total_is_reported_not_an_error(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $put = fn (array $body) => $this->putJson(route('ops.sites.agreement.update', $site), $body);

        foreach ([10000000, '99999999999999999999', 1e30] as $amount) {
            $put(['package_price' => $amount])->assertJsonValidationErrors('package_price');
            $put(['discount_type' => 'fixed', 'discount_value' => $amount])->assertJsonValidationErrors('discount_value');
            $this->postJson(route('ops.sites.agreement.addons.store', [$site, $this->addon('ek-dil')]), ['unit_price' => $amount])->assertJsonValidationErrors('unit_price');
            $package = $this->package('kurumsal');
            $this->putJson(route('ops.site-packages.update', $package), ['price_monthly' => $amount] + $package->only($package->getFillable()))->assertJsonValidationErrors('price_monthly');
        }

        // The largest values the forms take still add up.
        $put(['package_price' => Money::MAX_AMOUNT, 'discount_type' => 'percent', 'discount_value' => 100])->assertOk();
        $attach = function (int $quantity) use ($site): void {
            foreach (SiteAddon::query()->whereNull('exclusive_group')->get() as $addon) {
                $this->postJson(route('ops.sites.agreement.addons.store', [$site, $addon]), ['quantity' => $quantity, 'unit_price' => Money::MAX_AMOUNT])->assertOk();
            }
        };
        $attach(1000);
        $pricing = SiteAgreementPricing::for($site->agreement()->firstOrFail());
        $this->assertSame([true, false, '0.00'], [$pricing['complete'], $pricing['too_large'], $pricing['total']]);
        $this->assertSame('180009999819.99', $pricing['subtotal']);

        $attach(10000);
        $this->assertTrue(SiteAgreementPricing::for($site->agreement()->firstOrFail())['too_large']);
    }

    public function test_stored_numbers_beyond_the_bounds_do_not_break_the_card(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['package_price' => '9999999999.99', 'discount_type' => 'percent', 'discount_value' => '50']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 4_000_000_000, 'unit_price' => '9999999999.99'], null, null);

        $pricing = SiteAgreementPricing::for($site->agreement()->firstOrFail());
        $this->assertSame([false, true, null, []], [$pricing['complete'], $pricing['too_large'], $pricing['total'], $pricing['missing']]);
        $this->assertNull(Money::toMinor('99999999999999999999'));
        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.sites.show', $site))->assertOk()->assertSee(__('site_packages.card.too_large'));
    }

    public function test_slugs_follow_the_contract_and_bad_extra_modules_are_errors(): void
    {
        Queue::fake();
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $package = $this->package('kurumsal');
        $put = fn (array $changes) => $this->putJson(route('ops.site-packages.update', $package), $changes + $package->only($package->getFillable()));

        $error = $put(['extra_modules' => 'product_reviews, shop.x, Blog'])->assertJsonValidationErrors('extra_modules')->json('errors.extra_modules.0');
        $this->assertStringContainsString('shop.x, Blog', $error);
        $this->assertStringNotContainsString('product_reviews', $error);
        $put(['extra_modules' => str_repeat('a', 65)])->assertJsonValidationErrors('extra_modules');
        $put(['modules' => ['shop.x']])->assertJsonValidationErrors('modules.0');
        $put(['modules' => [str_repeat('a', 65)]])->assertJsonValidationErrors('modules.0');
        foreach (['a.b', '-a', str_repeat('a', 65)] as $slug) {
            $put(['slug' => $slug])->assertJsonValidationErrors('slug');
        }

        $put(['slug' => 'kurumsal_tr', 'modules' => ['blog'], 'extra_modules' => "product_reviews\n".str_repeat('a', 64)])->assertOk()
            ->assertJsonPath('package.modules', [str_repeat('a', 64), 'blog', 'product_reviews']);
    }

    public function test_texts_do_not_promise_that_limits_are_refused(): void
    {
        foreach (['tr' => ['yalnız ölçülüp gösterilir', 'reddedilir'], 'en' => ['only measured and shown', 'refused.']] as $locale => [$says, $never]) {
            $hint = __('site_packages.hints.mode', [], $locale);
            $this->assertStringContainsString($says, $hint);
            $this->assertStringEndsNotWith($never, $hint);
        }
        $this->assertSame(
            array_keys(Arr::dot(require lang_path('tr/site_packages.php'))),
            array_keys(Arr::dot(require lang_path('en/site_packages.php'))),
        );
    }
}
