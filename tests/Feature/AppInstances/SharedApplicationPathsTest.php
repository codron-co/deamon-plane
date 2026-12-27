<?php

namespace Tests\Feature\AppInstances;

use App\Console\Commands\ImportCoolifyApps\CoolifyFleetImporter;
use App\Console\Commands\ImportCoolifyApps\ImportPlanRow;
use App\Enums\Channel;
use App\Enums\DeploymentStatus;
use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Enums\WaitingDeployAction;
use App\Mcp\OpsRouteInvoker;
use App\Models\CoolifyEnvDefault;
use App\Models\CoolifySetting;
use App\Models\DatabaseServer;
use App\Models\Deployment;
use App\Models\RedisServer;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\CoreThemeHealer;
use App\Services\Coolify\CoolifyAppEnvSync;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Coolify\SharedApplicationException;
use App\Services\Databases\SiteDatabaseMover;
use App\Services\Databases\SiteRedisMover;
use App\Services\Ops\OpsCoolifyDeployQueue;
use App\Services\Ops\WaitingDeployQueue;
use App\Services\Sites\ChannelSwitcher;
use App\Services\Sites\ComposePackMigrator;
use App\Services\Sites\CoolifyDeploySettings;
use App\Services\Sites\SiteAgentSecretInjector;
use App\Services\Sites\SiteAppHealthFixer;
use App\Services\Sites\SiteAppHealthInspector;
use App\Services\Sites\SiteAttacher;
use App\Services\Sites\SiteEnvEditor;
use App\Services\Sites\SiteLanding;
use App\Services\Sites\SiteLifecycle;
use App\Services\Sites\SiteProvisioner;
use App\Services\Sites\ThemeDataVolume;
use App\Support\CoolifyWebhookSignature;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Every service, screen, tool and job that acts on a site's application, for a pooled
 * site and for two sites on one application: no HTTP at all, and nothing half done in
 * Plane.
 */
class SharedApplicationPathsTest extends AppInstanceTestCase
{
    /**
     * @return array<string, array{0: Closure(Site): mixed}>
     */
    public static function actions(): array
    {
        $coolify = static fn (Site $site): CoolifyApplicationService => CoolifyApplicationService::forSite($site);
        $actions = [
            'start' => fn (Site $s) => app(SiteLifecycle::class)->activate($s, null, null),
            'stop' => fn (Site $s) => app(SiteLifecycle::class)->deactivate($s, null, null),
            'purge' => fn (Site $s) => app(SiteLifecycle::class)->purge($s, null, null),
            'provision start' => fn (Site $s) => app(SiteProvisioner::class)->start($s->forceFill(['status' => SiteStatus::Draft])),
            'provision on cloudflare' => fn (Site $s) => app(SiteProvisioner::class)->provisionOnCloudflare($s),
            'provision on coolify' => fn (Site $s) => app(SiteProvisioner::class)->provisionOnCoolify($s),
            'provision deploy' => fn (Site $s) => app(SiteProvisioner::class)->startProvisionDeploy($s),
            'channel switch' => fn (Site $s) => app(ChannelSwitcher::class)->start($s, Channel::Alpha, User::factory()->create(), confirmed: true),
            'channel switch on coolify' => fn (Site $s) => app(ChannelSwitcher::class)->switchOnCoolify($s),
            'env sync' => fn (Site $s) => app(CoolifyAppEnvSync::class)->sync($s, $coolify($s)),
            'env set' => fn (Site $s) => app(SiteEnvEditor::class)->set($s, $coolify($s), 'SOME_KEY', 'value'),
            'env delete' => fn (Site $s) => app(SiteEnvEditor::class)->delete($s, $coolify($s), 'SOME_KEY'),
            'env fix' => fn (Site $s) => app(SiteEnvEditor::class)->fix($s, $coolify($s), Channel::Beta),
            'agent secret' => fn (Site $s) => app(SiteAgentSecretInjector::class)->inject($s, rotate: true),
            'domains' => fn (Site $s) => app(SiteLanding::class)->syncCoolifyDomains($s),
            'domains and redeploy' => fn (Site $s) => app(SiteLanding::class)->bindAndRedeploy($s),
            'auto deploy' => fn (Site $s) => app(CoolifyDeploySettings::class)->setAutoDeploy($s, true),
            'pin' => fn (Site $s) => app(CoolifyDeploySettings::class)->pin($s, str_repeat('a', 40)),
            'follow head' => fn (Site $s) => app(CoolifyDeploySettings::class)->followHead($s),
            'update to head' => fn (Site $s) => app(CoolifyDeploySettings::class)->updateToHead($s),
            'redeploy' => fn (Site $s) => app(CoolifyDeploySettings::class)->redeploy($s),
            'deploy after domains' => fn (Site $s) => app(CoolifyDeploySettings::class)->deployAfterDomainBind($s),
            'compose migration' => fn (Site $s) => app(ComposePackMigrator::class)->migrate($s),
            'theme data volume' => fn (Site $s) => app(ThemeDataVolume::class)->attach($s, true),
            'database prepare' => fn (Site $s) => app(SiteDatabaseMover::class)->prepare($s, DatabaseServer::factory()->create(), $coolify($s)),
            'database switch' => fn (Site $s) => app(SiteDatabaseMover::class)->switchTo($s, DatabaseServer::factory()->create(), $coolify($s)),
            'redis prepare' => fn (Site $s) => app(SiteRedisMover::class)->prepare($s, RedisServer::factory()->create()),
            'redis switch' => fn (Site $s) => app(SiteRedisMover::class)->switchTo($s, RedisServer::factory()->create(), $coolify($s)),
        ];
        foreach (['sync_env', 'migrate_compose', 'inject_secret', 'redeploy', 'bind_domains', 'restart_app', 'follow_head', 'stop_then_redeploy'] as $fix) {
            $actions['health fix '.$fix] = fn (Site $s) => app(SiteAppHealthFixer::class)->fix($s, $fix);
        }
        foreach (WaitingDeployAction::cases() as $action) {
            $actions['deploy line '.$action->value] = fn (Site $s) => app(WaitingDeployQueue::class)->request($s, $action, ['ref' => str_repeat('a', 40)], null, null);
        }

        return array_map(static fn (Closure $action): array => [$action], $actions);
    }

    #[DataProvider('actions')]
    public function test_refused_for_a_pooled_site(Closure $action): void
    {
        $this->assertLeavesEverythingAlone($action, $this->pooledSite());
    }

    #[DataProvider('actions')]
    public function test_refused_for_two_sites_on_one_application(Closure $action): void
    {
        [$one] = $this->sharingSites();

        $this->assertLeavesEverythingAlone($action, $one);
    }

    public function test_bulk_runs_report_the_blocked_site(): void
    {
        Http::fake();
        $sites = [$this->pooledSite(), ...$this->sharingSites()];
        $settings = app(CoolifyDeploySettings::class);
        $before = $this->state();

        $this->assertSame([0, 3], array_values(array_intersect_key(app(SiteLifecycle::class)->purgeMany($sites, null, null), ['ok' => 1, 'failed' => 1])));
        foreach ([$settings->redeployMany($sites), $settings->pinMany($sites, str_repeat('a', 40)), $settings->setAutoDeployMany($sites, true)] as $result) {
            $this->assertSame(0, $result['ok']);
            $this->assertSame(3, $result['failed']);
        }

        Http::assertNothingSent();
        $this->assertSame($before, $this->state());
    }

    public function test_the_core_theme_healer_does_not_restart_a_shared_application(): void
    {
        Http::fake();
        config()->set('ops.automation.core_theme_restart.enabled', true);
        $healer = app(CoreThemeHealer::class);

        foreach ([$this->pooledSite(), ...$this->sharingSites()] as $site) {
            $this->assertFalse($healer->healFromHealth($site, ['core_theme_in_sync' => false]));
            $this->assertFalse(Cache::has($healer->throttleKey($site)));
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_a_queued_deployment_keeps_its_place(): void
    {
        Http::fake();
        [$one] = $this->sharingSites();
        $deployment = Deployment::factory()->create(['site_id' => $one->id, 'coolify_deployment_uuid' => 'dep-1', 'status' => DeploymentStatus::Queued]);
        $queue = app(OpsCoolifyDeployQueue::class);

        $this->assertRefused(fn () => $queue->cancel($deployment));
        $this->assertRefused(fn () => $queue->forceStart($deployment));

        Http::assertNothingSent();
        $this->assertSame(DeploymentStatus::Queued, $deployment->refresh()->status);
        $this->assertDatabaseCount('deployments', 1);
    }

    public function test_the_jobs_page_cannot_cancel_or_start_a_remote_deployment_of_a_pool(): void
    {
        $this->pooledSite();
        CoolifySetting::factory()->create(['base_url' => 'https://coolify.test']);
        $running = ['deployment_uuid' => 'dep-pool', 'application_id' => self::POOL_APP, 'application_uuid' => self::POOL_APP, 'application_name' => 'havuz', 'status' => 'queued'];
        Http::fake(['*' => fn ($request) => Http::response(str_ends_with($request->url(), '/deployments') ? [$running] : $running)]);
        $queue = app(OpsCoolifyDeployQueue::class);

        foreach ([fn () => $queue->cancelRemote('dep-pool'), fn () => $queue->forceStartRemote('dep-pool')] as $call) {
            try {
                $call();
                $this->fail('Not refused.');
            } catch (Throwable $exception) {
                $this->assertNotInstanceOf(AssertionFailedError::class, $exception);
            }
        }

        // It has to read the deployment to learn whose it is; nothing is written.
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
        $this->assertDatabaseCount('deployments', 0);
    }

    public function test_a_pool_is_neither_imported_nor_offered_as_a_site(): void
    {
        $site = $this->pooledSite();
        $app = ['uuid' => self::POOL_APP, 'name' => 'pool-beta', 'git_repository' => 'codron-co/deamon', 'git_branch' => 'beta', 'build_pack' => 'dockercompose', 'status' => 'running:healthy', 'fqdn' => 'https://pool.example.test'];
        $own = ['uuid' => 'new-app', 'fqdn' => 'https://'.$site->primary_domain] + $app;
        $free = ['uuid' => 'free-app', 'fqdn' => 'https://bos.example.test'] + $app;
        CoolifySetting::factory()->create(['base_url' => 'https://coolify.test']);
        Http::fake(['*' => Http::response([$app, $own, $free])]);

        $offered = array_column(app(SiteAttacher::class)->attachableApps($this->connection), 'uuid');
        $this->assertNotContains(self::POOL_APP, $offered);
        $this->assertContains('free-app', $offered);

        $plan = collect(app(CoolifyFleetImporter::class)->plan(app(CoolifyApplicationService::class)->listApps()))->mapWithKeys(fn (ImportPlanRow $row): array => [$row->uuid => $row->note]);
        $this->assertSame(['shared pool', 'shared pool'], [$plan[self::POOL_APP], $plan['new-app']]);
        $this->assertNotSame('shared pool', $plan['free-app']);
    }

    public function test_a_webhook_of_a_shared_application_changes_neither_site(): void
    {
        Http::fake();
        CoolifySetting::factory()->create(['webhook_secret' => 'hook-secret']);
        $this->sharingSites();
        $this->pooledSite();
        $before = $this->state();

        foreach ([self::SHARED_APP, self::POOL_APP] as $uuid) {
            $body = json_encode(['event' => 'deployment_failed', 'deployment_uuid' => 'dep-'.$uuid, 'application_uuid' => $uuid]);
            $this->call('POST', '/webhooks/coolify', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_COOLIFY_SIGNATURE' => CoolifyWebhookSignature::sign('hook-secret', $body),
            ], $body)->assertSuccessful();
        }

        $this->assertSame($before, $this->state());
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }

    public function test_the_panel_and_the_mcp_tools_show_the_reason(): void
    {
        Http::fake();
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(OpsRole::SuperAdmin->value);
        $site = $this->pooledSite();
        $reason = __('coolify.errors.app_pooled', ['site' => $site->name, 'pool' => 'pool-beta']);

        $this->actingAs($user)->from(route('ops.sites.show', $site))->post(route('ops.sites.deactivate', $site))
            ->assertRedirect(route('ops.sites.show', $site))->assertSessionHas('error', $reason);
        $site->delete();
        $this->actingAs($user)->from(route('ops.sites'))->delete(route('ops.sites.purge', $site))->assertSessionHas('error', $reason);
        $this->assertNotNull(Site::withTrashed()->find($site->id));
        $site->restore();

        $result = app(OpsRouteInvoker::class)->invoke('ops.sites.deactivate', ['site' => $site], [], $user, null);
        $this->assertFalse($result['ok']);
        $this->assertSame($reason, $result['message']);

        Http::assertNothingSent();
    }

    public function test_app_health_names_the_shared_application_instead_of_an_unreachable_coolify(): void
    {
        Http::fake();
        $codes = fn (Site $site): array => array_map(fn ($issue) => $issue->code, app(SiteAppHealthInspector::class)->inspect($site)->issues);

        [$one] = $this->sharingSites();
        $this->assertContains('app_shared', $codes($one));
        $this->assertNotContains('coolify_unreachable', $codes($one));
        $this->assertNotContains('missing_app', $codes($this->pooledSite()));

        Http::assertNothingSent();
    }

    private function assertLeavesEverythingAlone(Closure $action, Site $site): void
    {
        Http::fake();
        CoolifyEnvDefault::factory()->create();
        $before = $this->state();

        $this->assertRefused(fn () => $action($site));

        Http::assertNothingSent();
        $this->assertSame($before, $this->state());
    }

    private function assertRefused(Closure $call): void
    {
        try {
            $call();
        } catch (Throwable $exception) {
            for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
                if ($current instanceof SharedApplicationException) {
                    $this->assertSame($current->getMessage(), $exception->getMessage());

                    return;
                }
            }

            throw $exception;
        }

        $this->fail('The call was not refused.');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return json_decode(json_encode([
            'sites' => DB::table('sites')->orderBy('id')->get(),
            'deployments' => DB::table('deployments')->get(),
            'instances' => DB::table('app_instances')->orderBy('id')->get(),
            'audit' => DB::table('audit_logs')->count(),
        ]), true);
    }
}
