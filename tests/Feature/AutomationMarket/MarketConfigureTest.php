<?php

namespace Tests\Feature\AutomationMarket;

use App\Jobs\ConfigureAutomationMarketJob;
use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Services\AutomationMarket\AutomationMarketConfigurer;
use App\Services\Sites\SiteSettingsAfterDeploy;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AutomationMarket\Support\MarketTestHelpers;
use Tests\TestCase;

class MarketConfigureTest extends TestCase
{
    use MarketTestHelpers;
    use RefreshDatabase;

    private const PATH = '*/internal/control/v1/automation-market/configure';

    public function test_the_address_is_pushed_signed_and_remembered(): void
    {
        Http::fake([self::PATH => Http::response(['ok' => true, 'data' => []])]);
        $site = $this->marketSite();

        $this->assertTrue(AutomationMarketConfigurer::needsPush($site));
        $this->assertTrue($this->configurer()->push($site));

        Http::assertSent(function (Request $request) use ($site): bool {
            $body = json_decode($request->body(), true);

            return $request->method() === 'POST'
                && $request->url() === 'https://acme-shop.test/internal/control/v1/automation-market/configure'
                && $request->hasHeader('X-Deamon-Signature')
                && array_keys($body) === ['schema', 'enabled', 'plane_base_url', 'plane_site_id']
                && $body['schema'] === 1 && $body['enabled'] === true && $body['plane_site_id'] === (string) $site->id;
        });
        $this->assertFalse(AutomationMarketConfigurer::needsPush($site));
        $this->assertNotSame([], ControlPlaneAgentSignature::headers('x', '')['headers']);
    }

    public function test_an_older_cms_is_unsupported_and_left_alone_until_its_next_deploy_or_a_week(): void
    {
        Http::fake([self::PATH => Http::response(['message' => 'Not Found'], 404)]);
        $site = $this->marketSite();

        $this->assertFalse($this->configurer()->push($site));
        $this->assertSame('unsupported', $this->state($site)->configure_error);
        $this->assertTrue(AutomationMarketConfigurer::needsPush($site));
        $this->assertSame(0, $this->configurer()->reconcile());

        $this->travel(8)->days();
        $this->assertSame(1, $this->configurer()->reconcile());
    }

    public function test_a_proxy_404_is_a_failure_and_is_tried_again(): void
    {
        Http::fake([self::PATH => Http::sequence()->push('404 page not found', 404)->push(['ok' => true])]);
        $site = $this->marketSite();

        $this->assertFalse($this->configurer()->push($site));
        $this->assertSame('http_404', $this->state($site)->configure_error);
        $this->assertSame(1, $this->configurer()->reconcile());
        $this->assertNull($this->state($site)->configure_error);
    }

    public function test_the_hourly_net_calls_few_sites_and_only_those_without_the_address(): void
    {
        config(['ops.automation_market.configure_per_hour' => 2]);
        Http::fake([self::PATH => Http::response(['ok' => true])]);
        foreach (['bir', 'iki', 'uc'] as $slug) {
            $this->marketSite($slug);
        }
        Site::factory()->create();

        $this->assertSame(2, $this->configurer()->reconcile());
        $this->assertSame(1, $this->configurer()->reconcile());
        $this->assertSame(0, $this->configurer()->reconcile());
        Http::assertSentCount(3);

        // Closing the market is told to every site, again a few at a time.
        config(['ops.automation_market.enabled' => false]);
        $this->assertSame(2, $this->configurer()->reconcile());
        $this->assertFalse(json_decode(Http::recorded()->last()[0]->body(), true)['enabled']);
    }

    public function test_a_finished_deploy_queues_one_push_until_the_site_accepts_it(): void
    {
        Queue::fake();
        $site = $this->marketSite();

        app(SiteSettingsAfterDeploy::class)->dispatchAutomationMarket($site);
        Queue::assertPushed(ConfigureAutomationMarketJob::class, 1);

        Http::fake([self::PATH => Http::response(['ok' => true])]);
        $this->configurer()->push($site);
        app(SiteSettingsAfterDeploy::class)->dispatchAutomationMarket($site);
        Queue::assertPushed(ConfigureAutomationMarketJob::class, 1);
    }

    public function test_the_job_does_not_fail_for_an_older_cms(): void
    {
        Http::fake([self::PATH => Http::response(['message' => 'Not Found'], 404)]);
        $site = $this->marketSite();

        ConfigureAutomationMarketJob::dispatchSync((string) $site->id);

        $this->assertSame('unsupported', $this->state($site)->configure_error);
    }

    private function configurer(): AutomationMarketConfigurer
    {
        return app(AutomationMarketConfigurer::class);
    }

    private function state(Site $site): AutomationMarketSite
    {
        return AutomationMarketSite::query()->findOrFail($site->id);
    }
}
