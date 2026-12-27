<?php

namespace Tests\Feature\AppInstances;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Coolify\CoolifyClient;
use App\Services\Coolify\Dto\CreateComposeAppRequest;
use App\Services\Coolify\Dto\CreateDockerImageAppRequest;
use App\Services\Coolify\SharedApplicationException;
use Closure;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * The narrow point: CoolifyClient refuses every write to an application that more
 * than one site depends on, before any HTTP.
 */
class CoolifyAppGuardTest extends AppInstanceTestCase
{
    /** Client methods that only read, or do not talk to Coolify. */
    private const READS = [
        '__construct', 'credentials', 'forSite', 'assertMayWrite', 'listApps', 'getApp', 'listServers', 'listProjects', 'listEnvironments',
        'listGithubApps', 'listPrivateKeys', 'listEnvs', 'getApplicationLogs', 'getDeployment', 'listAppDeployments',
        'listRunningDeployments', 'listStorages',
    ];

    /** Writes that name no existing application. */
    private const CREATES = ['createComposeApp', 'createDockerImageApp'];

    /**
     * @return array<string, array{0: Closure(CoolifyClient, string): mixed}>
     */
    public static function writes(): array
    {
        return [
            'addPersistentStorage' => [fn (CoolifyClient $c, string $u) => $c->addPersistentStorage($u, 'data', '/data')],
            'updateEnvs' => [fn (CoolifyClient $c, string $u) => $c->updateEnvs($u, ['APP_KEY' => 'x'])],
            'deleteEnv' => [fn (CoolifyClient $c, string $u) => $c->deleteEnv($u, 'env-1')],
            'patchApplication' => [fn (CoolifyClient $c, string $u) => $c->patchApplication($u, ['git_commit_sha' => 'HEAD'])],
            'upsertEnvOnService' => [fn (CoolifyClient $c, string $u) => $c->upsertEnvOnService($u, 'APP_KEY', 'x')],
            'setDomains' => [fn (CoolifyClient $c, string $u) => $c->setDomains($u, 'https://a.example.test')],
            'setImageDomains' => [fn (CoolifyClient $c, string $u) => $c->setImageDomains($u, 'https://a.example.test', 'bGFiZWxz')],
            'updateBranch' => [fn (CoolifyClient $c, string $u) => $c->updateBranch($u, 'beta')],
            'startApplication' => [fn (CoolifyClient $c, string $u) => $c->startApplication($u)],
            'stopApplication' => [fn (CoolifyClient $c, string $u) => $c->stopApplication($u)],
            'restartApplication' => [fn (CoolifyClient $c, string $u) => $c->restartApplication($u)],
            'deleteApplication' => [fn (CoolifyClient $c, string $u) => $c->deleteApplication($u, true)],
            'deploy' => [fn (CoolifyClient $c, string $u) => $c->deploy($u)],
        ];
    }

    public function test_every_client_method_is_a_known_read_a_create_or_covered_here(): void
    {
        $methods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(CoolifyClient::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        $known = [...self::READS, ...self::CREATES, ...array_keys(self::writes()), 'cancelDeployment'];

        $this->assertSame([], array_values(array_diff($methods, $known)), 'New client method: add it to READS or writes().');
        $this->assertSame([], array_values(array_diff($known, $methods)));
    }

    #[DataProvider('writes')]
    public function test_a_write_to_a_pool_application_sends_nothing(Closure $write): void
    {
        Http::fake();
        $site = $this->pooledSite();

        $this->assertRefused(fn () => $write(app(CoolifyClient::class), self::POOL_APP));
        $this->assertRefused(fn () => $write(app(CoolifyClient::class)->forSite($site), self::POOL_APP));
        // Even with another uuid: the site itself has no application to act on.
        $this->assertRefused(fn () => $write(app(CoolifyClient::class)->forSite($site), 'anything'));

        Http::assertNothingSent();
    }

    #[DataProvider('writes')]
    public function test_a_write_to_an_application_two_sites_hold_sends_nothing(Closure $write): void
    {
        Http::fake();
        [$one] = $this->sharingSites();

        $this->assertRefused(fn () => $write(app(CoolifyClient::class), self::SHARED_APP));
        $this->assertRefused(fn () => $write(CoolifyApplicationService::forSite($one)->client(), self::SHARED_APP));

        Http::assertNothingSent();
    }

    #[DataProvider('writes')]
    public function test_a_client_acting_for_one_site_cannot_write_to_the_application_of_another(Closure $write): void
    {
        Http::fake();
        $this->site('sahibi', 'own-app');
        $other = $this->site('baskasi', 'other-app');

        $this->assertRefused(fn () => $write(CoolifyApplicationService::forSite($other)->client(), 'own-app'));

        Http::assertNothingSent();
    }

    #[DataProvider('writes')]
    public function test_a_dedicated_site_still_reaches_coolify(Closure $write): void
    {
        Http::fake(['*' => Http::response(['uuid' => 'own-app', 'name' => 'x', 'deployment_uuid' => 'd-1', 'deployments' => [['deployment_uuid' => 'd-1']]])]);
        $site = $this->site('tek', 'own-app');

        $write(CoolifyApplicationService::forSite($site)->client(), 'own-app');

        Http::assertSent(fn ($request): bool => $request->method() !== 'GET' && str_contains($request->url(), 'own-app'));
    }

    public function test_the_service_reads_nothing_before_it_refuses(): void
    {
        Http::fake();
        $this->sharingSites();
        $service = app(CoolifyApplicationService::class);

        $this->assertRefused(fn () => $service->deploy(self::SHARED_APP));
        $this->assertRefused(fn () => $service->setDomains(self::SHARED_APP, 'https://a.example.test'));
        $this->assertRefused(fn () => $service->upsertEnvOnService(self::SHARED_APP, 'K', 'v'));

        Http::assertNothingSent();
    }

    public function test_a_pooled_site_can_neither_read_nor_create_an_application(): void
    {
        Http::fake();
        $service = CoolifyApplicationService::forSite($this->pooledSite());

        $this->assertRefused(fn () => $service->listEnvs(self::POOL_APP));
        $this->assertRefused(fn () => $service->getApp(self::POOL_APP));
        $this->assertRefused(fn () => $service->client()->createComposeApp(new CreateComposeAppRequest('p', 's', 'https://git.test/x', 'beta')));
        $this->assertRefused(fn () => $service->client()->createDockerImageApp(new CreateDockerImageAppRequest('p', 's', 'img', str_repeat('a', 40), ['a.test'])));

        Http::assertNothingSent();
    }

    public function test_one_blocked_application_in_a_deploy_list_blocks_the_list(): void
    {
        Http::fake();
        $this->site('tek', 'own-app');
        $this->pooledSite();

        $this->assertRefused(fn () => app(CoolifyClient::class)->deploy('own-app,'.self::POOL_APP));

        Http::assertNothingSent();
    }

    public function test_a_deployment_of_a_blocked_site_cannot_be_cancelled(): void
    {
        Http::fake();
        [$one] = $this->sharingSites();
        Deployment::factory()->create(['site_id' => $one->id, 'coolify_deployment_uuid' => 'dep-1', 'status' => DeploymentStatus::InProgress]);

        $this->assertRefused(fn () => app(CoolifyClient::class)->cancelDeployment('dep-1'));

        Http::assertNothingSent();
    }

    public function test_an_archived_site_still_counts_as_a_holder(): void
    {
        Http::fake();
        [$one, $two] = $this->sharingSites();
        $two->delete();

        $this->assertRefused(fn () => CoolifyApplicationService::forSite($one->refresh())->stopApplication(self::SHARED_APP));

        Http::assertNothingSent();
    }

    public function test_a_partial_or_stale_model_does_not_slip_through(): void
    {
        Http::fake();
        $stale = $this->site('eski', 'own-app');
        $pool = $this->pooledSite()->app_instance_id;
        $fresh = $stale->fresh();
        $fresh->forceFill(['coolify_app_uuid' => null, 'app_instance_id' => $pool])->save();
        $partial = Site::query()->whereKey($stale->id)->first(['id', 'name']);

        $this->assertRefused(fn () => CoolifyApplicationService::forSite($stale)->restartApplication('own-app'));
        $this->assertRefused(fn () => app(CoolifyClient::class)->forSite($partial)->restartApplication('own-app'));

        Http::assertNothingSent();
    }

    public function test_the_refusal_is_not_one_callers_swallow_or_retry(): void
    {
        $this->sharingSites();

        try {
            app(CoolifyClient::class)->stopApplication(self::SHARED_APP);
            $this->fail('Not refused.');
        } catch (SharedApplicationException $exception) {
            $this->assertFalse($exception->isNotFound() || $exception->isConflict() || $exception->isTransient());
            $this->assertStringContainsString('Bir', $exception->getMessage());
            $this->assertStringContainsString('Iki', $exception->getMessage());
        }
    }

    private function assertRefused(Closure $call): void
    {
        try {
            $call();
        } catch (SharedApplicationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The call was not refused.');
    }
}
