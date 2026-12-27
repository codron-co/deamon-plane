<?php

namespace Tests\Feature\AppInstances;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Coolify\CoolifyClient;
use App\Services\Coolify\Dto\CoolifyDeployment;
use App\Services\Coolify\SharedApplicationException;
use App\Services\Ops\OpsCoolifyDeployQueue;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A cancel names a deployment, not an application, so whose it is has to be proven first.
 */
class DeploymentCancelTest extends AppInstanceTestCase
{
    public function test_a_deployment_plane_has_no_row_for_is_not_cancelled(): void
    {
        Http::fake();
        $site = $this->site('bir', 'own-app');

        foreach ([app(CoolifyClient::class), app(CoolifyClient::class)->forSite($site)] as $client) {
            $this->assertRefused(fn () => $client->cancelDeployment('dep-unknown'));
        }

        Http::assertNothingSent();
    }

    public function test_a_site_cannot_cancel_a_deployment_of_another_site(): void
    {
        Http::fake();
        $site = $this->site('bir', 'own-app');
        $other = $this->site('iki', 'other-app');
        Deployment::factory()->create(['site_id' => $other->id, 'coolify_deployment_uuid' => 'dep-other', 'status' => DeploymentStatus::InProgress]);

        $this->assertRefused(fn () => CoolifyApplicationService::forSite($site)->cancelDeployment('dep-other'));
        $this->assertRefused(fn () => CoolifyApplicationService::forSite($site)->cancelDeployment('dep-other', 'own-app'));

        Http::assertNothingSent();
    }

    public function test_a_verified_application_has_to_be_the_callers_own(): void
    {
        Http::fake(['*' => Http::response(['message' => 'ok'])]);
        $site = $this->site('bir', 'own-app');
        $this->site('iki', 'other-app');
        $this->pooledSite();

        $this->assertRefused(fn () => CoolifyApplicationService::forSite($site)->cancelDeployment('dep-x', 'other-app'));
        $this->assertRefused(fn () => CoolifyApplicationService::forSite($site)->cancelDeployment('dep-x', self::POOL_APP));
        $this->assertRefused(fn () => CoolifyApplicationService::forSite($site)->cancelDeployment('dep-x', 'app-nobody-holds'));
        Http::assertNothingSent();

        CoolifyApplicationService::forSite($site)->cancelDeployment('dep-x', 'own-app');
        Http::assertSentCount(1);
    }

    public function test_the_application_uuid_wins_over_coolifys_numeric_id(): void
    {
        $this->assertSame('app-1', CoolifyDeployment::fromArray(['application_id' => 46, 'application_uuid' => 'app-1'])->applicationUuid);
        $this->assertSame('46', CoolifyDeployment::fromArray(['application_id' => 46, 'application_uuid' => ''])->applicationUuid);
        $this->assertNull(CoolifyDeployment::fromArray([])->applicationUuid);
    }

    public function test_a_remote_deployment_is_cancelled_by_its_application_uuid(): void
    {
        $site = $this->site('bir', 'own-app');
        $this->fakeCoolify(['application_id' => 46, 'application_uuid' => 'own-app', 'application_name' => 'something else']);

        $row = app(OpsCoolifyDeployQueue::class)->cancelRemote('dep-1');

        $this->assertSame([$site->id, DeploymentStatus::Cancelled], [$row?->site_id, $row?->status]);
        $this->assertSame(['POST /api/v1/deployments/dep-1/cancel'], $this->writes());
    }

    /**
     * What Coolify answers today: a numeric application id and a name, no uuid.
     */
    public function test_without_a_uuid_the_sites_own_deployment_list_decides(): void
    {
        $site = $this->site('bir', 'own-app');
        $this->fakeCoolify(['application_id' => 46, 'application_name' => 'Bir'], ['own-app' => ['dep-0', 'dep-1']]);

        $row = app(OpsCoolifyDeployQueue::class)->cancelRemote('dep-1');

        $this->assertSame($site->id, $row?->site_id);
        $this->assertSame(['POST /api/v1/deployments/dep-1/cancel'], $this->writes());
    }

    public function test_a_queued_remote_deployment_can_still_be_forced(): void
    {
        $site = $this->site('bir', 'own-app');
        $this->fakeCoolify(['application_id' => 46, 'application_name' => 'Bir'], ['own-app' => ['dep-1']]);

        $row = app(OpsCoolifyDeployQueue::class)->forceStartRemote('dep-1');

        $this->assertSame([$site->id, 'dep-new'], [$row->site_id, $row->coolify_deployment_uuid]);
        $this->assertSame(['POST /api/v1/deployments/dep-1/cancel', 'POST /api/v1/applications/own-app/start'], $this->writes());
    }

    public function test_the_same_name_alone_writes_nothing(): void
    {
        $this->site('bir', 'own-app');
        $queue = app(OpsCoolifyDeployQueue::class);

        // A foreign application called like the site: by numeric id, and by a uuid no site holds.
        foreach ([['application_id' => 46], ['application_id' => 46, 'application_uuid' => 'foreign-app']] as $identity) {
            $this->fakeCoolify($identity + ['application_name' => 'Bir'], ['own-app' => ['dep-0']]);

            foreach ([fn () => $queue->cancelRemote('dep-1'), fn () => $queue->forceStartRemote('dep-1')] as $call) {
                try {
                    $call();
                    $found = true;
                } catch (NotFoundHttpException) {
                    $found = false;
                }
                $this->assertFalse($found, 'Matched by name.');
            }
        }

        $this->assertSame([], $this->writes());
        $this->assertDatabaseCount('deployments', 0);
    }

    public function test_of_two_sites_with_one_name_the_owner_is_picked(): void
    {
        $this->site('bir', 'app-a', ['name' => 'Ayni']);
        $owner = $this->site('iki', 'app-b', ['name' => 'Ayni']);
        $this->site('uc', 'app-c', ['name' => 'Ayni']);
        $this->fakeCoolify(['application_id' => 46, 'application_name' => 'ayni'], ['app-a' => [], 'app-b' => ['dep-1'], 'app-c' => []]);

        $this->assertSame($owner->id, app(OpsCoolifyDeployQueue::class)->cancelRemote('dep-1')?->site_id);
    }

    /**
     * @param  array<string, mixed>  $deployment
     * @param  array<string, list<string>>  $lists  application uuid => its deployments
     */
    private function fakeCoolify(array $deployment, array $lists = []): void
    {
        $this->connection->forceFill(['is_enabled' => true])->save();
        Http::swap(new Factory);
        Http::fake(['*' => function (Request $request) use ($deployment, $lists) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/start') => Http::response(['deployment_uuid' => 'dep-new']),
                str_contains($path, '/deployments/applications/') => Http::response([
                    'count' => 1,
                    'deployments' => array_map(static fn (string $uuid): array => ['deployment_uuid' => $uuid, 'status' => 'queued'], $lists[basename($path)] ?? []),
                ]),
                default => Http::response(['deployment_uuid' => 'dep-1', 'status' => 'queued'] + $deployment),
            };
        }]);
    }

    /**
     * @return list<string>
     */
    private function writes(): array
    {
        return Http::recorded(static fn (Request $request): bool => $request->method() !== 'GET')
            ->map(static fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
            ->values()->all();
    }

    private function assertRefused(callable $call): void
    {
        try {
            $call();
        } catch (SharedApplicationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Not refused.');
    }
}
