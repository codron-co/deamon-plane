<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\PushSiteEntitlementsJob;
use App\Jobs\ReconcileSiteEntitlementsJob;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Services\Agent\AgentHealthResult;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementPricing;
use App\Services\SitePackages\SiteEntitlements;
use App\Services\SitePackages\SiteEntitlementsAgent;
use App\Services\SitePackages\SiteUsage;
use App\Services\Sites\SiteSettingsAfterDeploy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class SiteEntitlementsTest extends SitePackageTestCase
{
    public function test_package_and_addons_are_merged_and_unlimited_stays_unlimited(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal-plus');
        $manager = app(SiteAgreementManager::class);
        $manager->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 2], null, null);
        $manager->saveAddon($site, $this->addon('ek-urun'), ['quantity' => 3], null, null);
        $manager->saveAddon($site, $this->addon('toplu-mail'), [], null, null);

        $entitlements = SiteEntitlements::forSite($site->refresh());

        $this->assertSame(7, $entitlements->limits['languages']);
        $this->assertSame(2500, $entitlements->limits['products']);
        $this->assertSame(1500, $entitlements->limits['sellable_products']);
        $this->assertNull($entitlements->limits['blog_posts']);
        $this->assertContains('newsletter-pro', $entitlements->modules);
        $sorted = $entitlements->modules;
        sort($sorted);
        $this->assertSame(array_values(array_unique($sorted)), $entitlements->modules);

        // An add-on on a package without limits changes none of them.
        $this->agree($site, 'gelistirici');
        $free = SiteEntitlements::forSite($site->refresh());
        $this->assertTrue($free->allModules);
        $this->assertSame([], $free->modules);
        $this->assertSame([null], array_values(array_unique($free->limits)));
    }

    /**
     * @param  list<mixed>|null  $features
     * @return array<string, mixed>
     */
    private function healthWith(?array $features, int $revision = 1): array
    {
        return ['last_health_at' => now(), 'last_health_payload' => AgentHealthResult::fromCmsPayload([
            'ok' => true, 'deamon_version' => '9.9.9', 'queue_ok' => true,
            'entitlements' => ['assigned' => true, 'revision' => $revision, 'mode' => 'observe', 'package' => 'kurumsal'] + ($features === null ? [] : ['features' => $features]),
        ], 200)->summary];
    }

    public function test_only_a_cms_that_takes_it_gets_the_address_of_plane(): void
    {
        Queue::fake();
        config()->set('app.url', 'https://plane.example.com');
        $site = $this->site($this->healthWith(null));
        $this->agree($site);
        $body = fn (): array => SiteEntitlements::body($site->fresh()->agreement);
        $before = $body();
        $this->assertSame(['schema', 'revision', 'mode', 'package', 'addons', 'modules', 'limits'], array_keys($before));

        $site->forceFill($this->healthWith(['something_else']))->save();
        $this->assertSame(json_encode($before), json_encode($body()));

        $site->forceFill($this->healthWith(['plane_connection']))->save();
        $this->assertSame($before + ['plane_base_url' => 'https://plane.example.com', 'plane_site_id' => $site->id], $body());

        app(SiteAgreementManager::class)->clear($site, null, null);
        $this->assertSame(['schema' => 1, 'revision' => 2, 'clear' => true], $body());
    }

    public function test_an_address_that_is_not_an_https_root_is_left_out(): void
    {
        Queue::fake();
        $site = $this->site($this->healthWith(['plane_connection']));
        $this->agree($site);

        $urls = [
            'https://plane.example.com/' => 'https://plane.example.com',
            'http://plane.example.com' => 'https://plane.example.com',
            'https://plane.example.com:8443' => 'https://plane.example.com:8443',
            'http://localhost:8088' => null,
            'https://plane.example.com/panel' => null,
            'https://plane.example.com?a=1' => null,
            'https://user@plane.example.com' => null,
            'https://'.str_repeat('a.', 125).'example.com' => null,
            'plane.example.com' => null,
            '' => null,
        ];
        foreach ($urls as $configured => $sent) {
            config()->set('app.url', $configured);
            $body = SiteEntitlements::body($site->fresh()->agreement);
            $this->assertSame($sent, $body['plane_base_url'] ?? null, $configured);
            $this->assertSame($sent !== null, array_key_exists('plane_site_id', $body), $configured);
            $this->assertSame(1, $body['revision']);
        }
    }

    public function test_a_cms_that_learns_to_take_the_address_gets_it_once(): void
    {
        Queue::fake();
        config()->set('app.url', 'https://plane.example.com');
        $site = $this->site($this->healthWith(null));
        $this->agree($site);
        $this->fakeCms();
        $pass = fn () => (new ReconcileSiteEntitlementsJob)->handle(app(SiteEntitlementsAgent::class));

        $pass();
        $pass();
        $this->assertCount(1, $this->pushes());
        $this->assertArrayNotHasKey('plane_base_url', $this->pushes()[0]);

        // The CMS was updated; the next health says what it takes.
        $this->travel(2)->hours();
        $site->forceFill($this->healthWith(['plane_connection']))->save();
        $pass();
        $pass();
        $this->assertCount(2, $this->pushes());
        $this->assertSame(['https://plane.example.com', $site->id, 1], [$this->pushes()[1]['plane_base_url'], $this->pushes()[1]['plane_site_id'], $this->pushes()[1]['revision']]);

        // Plane moved: sent once more under the same revision.
        config()->set('app.url', 'https://new.example.com');
        $pass();
        $pass();
        $this->assertCount(3, $this->pushes());
        $this->assertSame(1, $site->agreement()->first()->revision);

        // An address that cannot be sent is no reason to push.
        config()->set('app.url', 'http://localhost:8088');
        $pass();
        $this->assertCount(3, $this->pushes());

        // Nor is it for a site whose package was taken away.
        config()->set('app.url', 'https://plane.example.com');
        app(SiteAgreementManager::class)->clear($site, null, null);
        $pass();
        $pass();
        $this->assertCount(4, $this->pushes());
        $this->assertSame(['schema' => 1, 'revision' => 2, 'clear' => true], $this->pushes()[3]);
    }

    public function test_health_keeps_a_short_list_of_feature_slugs(): void
    {
        $features = fn (mixed $value): mixed => AgentHealthResult::fromCmsPayload(['ok' => true, 'deamon_version' => '9.9.9', 'entitlements' => ['features' => $value]], 200)->summary['entitlements']['features'] ?? null;

        $this->assertSame(['plane_connection'], $features(['plane_connection', 'plane_connection', '<b>', 7, ['x'], "a\n", str_repeat('a', 65), 'Büyük']));
        $this->assertCount(32, $features(array_map(static fn (int $i): string => 'f'.$i, range(1, 100))));
        $this->assertNull($features('plane_connection'));
    }

    public function test_the_body_follows_the_contract_and_carries_no_commercial_terms(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site, 'kurumsal', [
            'mode' => 'enforce', 'period' => 'yearly', 'package_price' => '98765.43', 'discount_type' => 'percent', 'discount_value' => '12.34',
            'note' => 'GIZLI-NOT', 'ends_at' => '2031-05-06',
        ]);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 2, 'unit_price' => '4321.00'], null, null);

        $body = SiteEntitlements::body($site->agreement()->firstOrFail());

        $this->assertSame(['schema', 'revision', 'mode', 'package', 'addons', 'modules', 'limits'], array_keys($body));
        $this->assertSame(1, $body['schema']);
        $this->assertSame(2, $body['revision']);
        $this->assertSame('enforce', $body['mode']);
        $this->assertSame(['slug' => 'kurumsal', 'name' => 'Kurumsal'], $body['package']);
        $this->assertSame([['slug' => 'ek-dil', 'name' => 'Ek Dil', 'quantity' => 2]], $body['addons']);
        $this->assertSame(['all', 'slugs'], array_keys($body['modules']));
        $this->assertSame(['pages', 'languages', 'products', 'sellable_products', 'blog_posts', 'forms', 'admins', 'storage_mb'], array_keys($body['limits']));
        $json = json_encode($body);
        foreach (['98765', '12.34', '4321', 'GIZLI-NOT', '2031', 'yearly', 'price', 'discount', 'note'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_total_uses_special_prices_then_the_discount_in_kurus(): void
    {
        Queue::fake();
        $this->package('kurumsal')->update(['price_monthly' => '1000.00', 'price_yearly' => '9999.99']);
        $this->addon('ek-dil')->update(['price_monthly' => '33.33']);
        $site = $this->site();
        $agreement = $this->agree($site, 'kurumsal', ['package_price' => '899.99', 'discount_type' => 'percent', 'discount_value' => '12.50']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 3], null, null);

        $pricing = SiteAgreementPricing::for($agreement->fresh());

        $this->assertTrue($pricing['complete']);
        $this->assertSame('1099.99', $pricing['list_total']);
        $this->assertSame('999.98', $pricing['subtotal']);
        $this->assertSame('125.00', $pricing['discount']);
        $this->assertSame('874.98', $pricing['total']);

        // A fixed discount never goes below zero.
        $agreement = $this->agree($site, 'kurumsal', ['discount_type' => 'fixed', 'discount_value' => '5000']);
        $this->assertSame('0.00', SiteAgreementPricing::for($agreement->fresh())['total']);
    }

    public function test_a_missing_price_is_missing_and_currencies_do_not_mix(): void
    {
        Queue::fake();
        $this->package('kurumsal')->update(['price_monthly' => '1000.00']);
        $site = $this->site();
        $agreement = $this->agree($site);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), [], null, null);

        $pricing = SiteAgreementPricing::for($agreement->fresh());
        $this->assertFalse($pricing['complete']);
        $this->assertNull($pricing['total']);
        $this->assertSame(['Ek Dil'], $pricing['missing']);

        $this->addon('ek-dil')->update(['price_monthly' => '10.00', 'currency' => 'USD']);
        $pricing = SiteAgreementPricing::for($agreement->fresh());
        $this->assertTrue($pricing['currency_mismatch']);
        $this->assertNull($pricing['total']);

        // A price of zero somebody typed is a price.
        $this->addon('ek-dil')->update(['price_monthly' => '0.00', 'currency' => 'TRY']);
        $this->assertSame('1000.00', SiteAgreementPricing::for($agreement->fresh())['total']);
    }

    public function test_revision_grows_only_when_the_cms_body_changes_and_never_goes_back(): void
    {
        Queue::fake();
        $site = $this->site();
        $manager = app(SiteAgreementManager::class);
        $revision = fn (): int => (int) SiteAgreement::query()->where('site_id', $site->id)->value('revision');

        $this->agree($site);
        $this->assertSame(1, $revision());
        $this->agree($site, 'kurumsal', ['note' => 'x', 'package_price' => '10.00', 'discount_type' => 'fixed', 'discount_value' => '1', 'ends_at' => '2030-01-01', 'period' => 'yearly']);
        $this->assertSame(1, $revision());
        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);
        $this->assertSame(2, $revision());
        $manager->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1], null, null);
        $this->assertSame(3, $revision());
        $manager->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1, 'unit_price' => '5.00'], null, null);
        $this->assertSame(3, $revision());
        $manager->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 4], null, null);
        $this->assertSame(4, $revision());
        $manager->removeAddon($site, $this->addon('ek-dil'), null, null);
        $this->assertSame(5, $revision());
        $this->assertTrue($manager->clear($site, null, null));
        $this->assertSame(6, $revision());
        $this->assertFalse($manager->clear($site, null, null));
        $this->assertSame(['schema' => 1, 'revision' => 6, 'clear' => true], SiteEntitlements::body($site->agreement()->firstOrFail()));

        // Assigned again: clean terms, the revision goes on.
        $again = $this->agree($site, 'kurumsal-plus')->fresh();
        $this->assertSame(7, $again->revision);
        $this->assertSame('observe', $again->mode);
        $this->assertNull($again->note);
        $this->assertNull($again->package_price);
    }

    public function test_a_rolled_back_change_queues_no_push(): void
    {
        $this->fakeCms();
        $site = $this->site();

        try {
            DB::transaction(function () use ($site): void {
                $this->agree($site);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull($site->agreement()->first());
        Http::assertNothingSent();
    }

    public function test_a_change_is_pushed_signed_and_recorded(): void
    {
        $this->fakeCms();
        $site = $this->site();

        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);

        $this->assertCount(1, $this->pushes());
        $this->assertSame(1, $this->pushes()[0]['revision']);
        Http::assertSent(fn ($request): bool => $request->hasHeader('X-Deamon-Signature') || collect($request->headers())->keys()->contains(fn ($name): bool => str_contains(strtolower($name), 'signature')));
        $agreement = $site->agreement()->firstOrFail();
        $this->assertSame(1, $agreement->pushed_revision);
        $this->assertSame(SiteAgreement::PUSH_IN_SYNC, $agreement->pushState());
        $this->assertNull($agreement->push_error);
    }

    public function test_a_push_refreshes_what_the_stored_health_says_about_the_package(): void
    {
        Http::fake([self::ENTITLEMENTS_URL => fn (Request $request) => Http::response(['ok' => true, 'entitlements' => [
            'assigned' => true, 'revision' => $request->data()['revision'], 'mode' => 'enforce', 'package' => 'kurumsal', 'modules' => ['blog'],
        ]])]);
        $site = $this->site($this->healthWith(['plane_connection'], 0));

        $this->agree($site, 'kurumsal', ['mode' => 'enforce']);

        $site->refresh();
        $this->assertSame(['assigned' => true, 'revision' => 1, 'mode' => 'enforce', 'package' => 'kurumsal'], $site->reportedEntitlements());
        $this->assertTrue($site->supportsPlaneConnection());
        $this->assertArrayNotHasKey('modules', $site->last_health_payload['entitlements']);
    }

    public function test_an_older_cms_is_recorded_as_unsupported_and_not_retried(): void
    {
        Http::fake([self::ENTITLEMENTS_URL => Http::response(['message' => 'Not Found'], 404)]);
        $site = $this->site();

        $this->agree($site);

        $this->assertSame('unsupported', $site->agreement()->value('push_error'));
        Http::assertSentCount(1);

        // Hourly pass: still an old CMS, no call.
        (new ReconcileSiteEntitlementsJob)->handle(app(SiteEntitlementsAgent::class));
        Http::assertSentCount(1);
    }

    public function test_a_health_without_the_marker_means_no_call_at_all(): void
    {
        $site = $this->site(['last_health_payload' => ['ok' => true, 'deamon_version' => '1.2.0']]);

        $this->agree($site);

        $this->assertSame('unsupported', $site->agreement()->value('push_error'));
        Http::assertNothingSent();
    }

    public function test_timeouts_are_recorded_and_left_to_the_queue_retry(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        Http::fake([self::ENTITLEMENTS_URL => fn () => throw new ConnectionException('timeout')]);

        try {
            (new PushSiteEntitlementsJob($site->id))->handle(app(SiteEntitlementsAgent::class));
            $this->fail('The job has to fail so the queue tries it again.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($site->id, $exception->getMessage());
        }

        $agreement = $site->agreement()->firstOrFail();
        $this->assertSame('timeout', $agreement->push_error);
        $this->assertNull($agreement->pushed_revision);
        $this->assertSame(SiteAgreement::PUSH_FAILED, $agreement->pushState());
    }

    public function test_a_stale_revision_waits_for_the_super_admin_push(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        Http::fake([self::ENTITLEMENTS_URL => function ($request) {
            if ($request->method() === 'GET') {
                return Http::response(['ok' => true, 'entitlements' => ['assigned' => true, 'revision' => 41]]);
            }
            $revision = $request->data()['revision'];

            return $revision < 41
                ? Http::response(['ok' => false, 'error' => 'stale_revision'], 409)
                : Http::response(['ok' => true, 'entitlements' => ['revision' => $revision]]);
        }]);

        (new PushSiteEntitlementsJob($site->id))->handle(app(SiteEntitlementsAgent::class));
        $this->assertSame('stale_revision', $site->agreement()->value('push_error'));

        $this->actingAs($this->user(OpsRole::Operator))->postJson(route('ops.sites.agreement.push', $site))->assertUnprocessable();
        $this->assertSame(1, $site->agreement()->value('revision'));

        $this->actingAs($this->user(OpsRole::SuperAdmin))->postJson(route('ops.sites.agreement.push', $site))
            ->assertOk()->assertJsonPath('push.revision', 42)->assertJsonPath('push.state', 'in_sync');
        $this->assertSame(42, $site->agreement()->value('pushed_revision'));
        $this->assertSame(1, AuditLog::query()->where('action', 'site.entitlements.pushed')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'site.entitlements.push_failed')->count());
    }

    public function test_two_pushes_for_one_site_never_run_together(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $lock = Cache::lock(SiteEntitlementsAgent::lockKey($site), 60);
        $this->assertTrue($lock->get());

        $this->actingAs($this->user(OpsRole::SuperAdmin))->postJson(route('ops.sites.agreement.push', $site))
            ->assertConflict()->assertJsonPath('type', 'push_in_progress');

        Http::assertNothingSent();
        $this->assertNull($site->agreement()->value('push_error'));
        $lock->release();
    }

    public function test_the_push_sends_the_state_of_the_moment_it_runs(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->agree($site);
        $stale = Site::query()->with('agreement')->findOrFail($site->id);
        $this->agree($site, 'kurumsal-plus');
        $this->fakeCms();

        app(SiteEntitlementsAgent::class)->push($stale);

        $this->assertSame(2, $this->pushes()[0]['revision']);
        $this->assertSame('kurumsal-plus', $this->pushes()[0]['package']['slug']);
    }

    public function test_a_site_without_an_agreement_is_never_called(): void
    {
        $site = $this->site(['last_health_payload' => ['ok' => true, 'deamon_version' => '9.9.9', 'entitlements' => ['assigned' => false, 'revision' => 0]]]);

        (new PushSiteEntitlementsJob($site->id, ignoreCapability: true))->handle(app(SiteEntitlementsAgent::class));
        (new ReconcileSiteEntitlementsJob)->handle(app(SiteEntitlementsAgent::class));
        app(SiteSettingsAfterDeploy::class)->dispatchEntitlements($site);
        $this->actingAs($this->user(OpsRole::SuperAdmin))->postJson(route('ops.sites.agreement.push', $site))->assertUnprocessable();

        Http::assertNothingSent();
        $this->assertSame(0, SiteAgreement::query()->count());
    }

    public function test_a_draft_gets_its_package_after_the_deploy(): void
    {
        Queue::fake();
        $site = $this->site(['status' => SiteStatus::Draft]);
        $this->agree($site);
        Queue::assertNothingPushed();

        app(SiteSettingsAfterDeploy::class)->dispatchEntitlements($site->refresh());
        Queue::assertPushed(PushSiteEntitlementsJob::class, 1);

        // Already accepted: a later deploy pushes nothing.
        Queue::fake();
        $site->agreement()->update(['pushed_revision' => 1, 'pushed_at' => now()]);
        app(SiteSettingsAfterDeploy::class)->dispatchEntitlements($site->refresh());
        Queue::assertNothingPushed();
    }

    public function test_the_hourly_pass_heals_missed_and_drifted_sites_only(): void
    {
        Queue::fake();
        $health = fn (int $revision): array => ['last_health_at' => now(), 'last_health_payload' => ['ok' => true, 'deamon_version' => '9.9.9', 'entitlements' => ['assigned' => true, 'revision' => $revision]]];
        $site = $this->site($health(1));
        $this->agree($site);
        $this->fakeCms();
        $pass = fn () => (new ReconcileSiteEntitlementsJob)->handle(app(SiteEntitlementsAgent::class));

        $pass();
        $this->assertCount(1, $this->pushes());
        $pass();
        $this->assertCount(1, $this->pushes());

        // The CMS database was restored: health now reports another revision.
        $this->travel(2)->hours();
        $site->forceFill($health(0))->save();
        $pass();
        $this->assertCount(2, $this->pushes());
    }

    public function test_health_keeps_only_clean_entitlement_and_usage_values(): void
    {
        $result = AgentHealthResult::fromCmsPayload([
            'ok' => true, 'deamon_version' => '9.9.9', 'queue_ok' => true,
            'entitlements' => ['assigned' => 1, 'revision' => '7', 'mode' => ['x'], 'package' => 'kurumsal', 'secret' => 'no'],
            'usage' => ['pages' => 3, 'languages' => -1, 'products' => '5', 'storage_mb' => 12, 'custom_pages' => 2, 'evil' => 'x'],
        ], 200);

        $this->assertSame(['assigned', 'revision', 'mode', 'package'], array_keys($result->summary['entitlements']));
        $this->assertFalse($result->summary['entitlements']['assigned']);
        $this->assertSame('kurumsal', $result->summary['entitlements']['package']);
        $this->assertSame(3, $result->summary['usage']['pages']);
        $this->assertNull($result->summary['usage']['languages']);
        $this->assertNull($result->summary['usage']['products']);
        $this->assertSame(2, $result->summary['usage']['custom_pages']);
        $this->assertArrayNotHasKey('evil', $result->summary['usage']);

        $old = AgentHealthResult::fromCmsPayload(['ok' => true, 'deamon_version' => '1.0.0', 'queue_ok' => true], 200);
        $this->assertNull($old->summary['entitlements'] ?? null);
        $this->assertNull($old->summary['usage'] ?? null);
    }

    public function test_usage_is_compared_with_the_limits(): void
    {
        Queue::fake();
        $site = $this->site(['last_health_at' => now(), 'last_health_payload' => [
            'ok' => true,
            'usage' => ['pages' => 16, 'languages' => 3, 'products' => 80, 'sellable_products' => 0, 'blog_posts' => 5, 'forms' => null, 'admins' => 1, 'storage_mb' => 100],
        ]]);
        $this->agree($site);

        $states = array_column(SiteUsage::rows($site, SiteEntitlements::forSite($site)), 'state', 'key');

        $this->assertSame(['pages' => 'over', 'languages' => 'full', 'products' => 'near', 'sellable_products' => 'ok', 'blog_posts' => 'ok', 'forms' => 'unknown', 'admins' => 'ok', 'storage_mb' => 'ok'], $states);
    }
}
