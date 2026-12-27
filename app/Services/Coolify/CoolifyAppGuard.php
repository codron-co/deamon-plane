<?php

namespace App\Services\Coolify;

use App\Models\AppInstance;
use App\Models\Deployment;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Refuses application-level Coolify operations that would hit more than one site.
 *
 * CoolifyClient::request() asks it before every HTTP call, so no path to Coolify goes
 * around it. Two questions:
 *   - a client bound to a site (CoolifyApplicationService::forSite): may this site act
 *     on an application at all? Asked for reads too, so a read-then-write flow stops
 *     before its first request and a pool's env never lands in one site's record.
 *   - any write: does the application in the URL belong to one site only?
 *
 * Services that change Plane rows, DNS or databases before their first Coolify call
 * also call assertSite() first, so a refusal leaves nothing half done.
 *
 * Archived sites count: their application runs until purge. The answer always comes
 * from the database; callers hold partial or stale models.
 */
class CoolifyAppGuard
{
    /** POST /applications/{one of these} creates an application. */
    private const CREATE_ENDPOINTS = ['public', 'private-github-app', 'private-deploy-key', 'dockerimage'];

    /**
     * @throws SharedApplicationException
     */
    public function assertSite(Site $site): void
    {
        $refusal = $this->siteRefusal($site);

        if ($refusal !== null) {
            throw $this->logged($refusal, ['site_id' => $site->getKey()]);
        }
    }

    /**
     * assertSite() for a service whose callers catch its own exception type.
     *
     * @param  class-string<RuntimeException>  $as
     *
     * @throws RuntimeException
     */
    public function assertSiteAs(string $as, Site $site): void
    {
        try {
            $this->assertSite($site);
        } catch (SharedApplicationException $exception) {
            throw new $as($exception->getMessage(), $exception->status, $exception);
        }
    }

    public function allowsSite(Site $site): bool
    {
        return $this->siteRefusal($site) === null;
    }

    /**
     * @param  Site|null  $site  the site the caller acts for, when it is known
     *
     * @throws SharedApplicationException
     */
    public function assertApplication(string $uuid, ?Site $site = null): void
    {
        // Coolify's /deploy takes a comma separated list.
        foreach (array_filter(array_map(trim(...), explode(',', $uuid))) as $one) {
            $refusal = $this->applicationRefusal($one, $site);

            if ($refusal !== null) {
                throw $this->logged($refusal, ['coolify_app_uuid' => $one, 'site_id' => $site?->getKey()]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  string|null  $deploymentOwner  uuid of the application a deployment in the path was found to belong to
     *
     * @throws SharedApplicationException
     */
    public function assertRequest(string $method, string $path, array $query, ?Site $site, ?string $deploymentOwner = null): void
    {
        if ($site instanceof Site) {
            $this->assertSite($site);
        }

        if (strtoupper($method) === 'GET') {
            return;
        }

        $segments = explode('/', trim($path, '/'));

        if ($segments[0] === 'deploy' && count($segments) === 1 && filled($query['uuid'] ?? null)) {
            $this->assertApplication((string) $query['uuid'], $site);

            return;
        }

        if ($segments[0] === 'deployments' && ($segments[2] ?? '') === 'cancel') {
            $this->assertDeployment($segments[1], $site, trim((string) $deploymentOwner));

            return;
        }

        if ($segments[0] === 'applications' && filled($segments[1] ?? null)) {
            $creates = strtoupper($method) === 'POST' && count($segments) === 2;

            if (! $creates) {
                $this->assertApplication($segments[1], $site);

                return;
            }

            if (in_array($segments[1], self::CREATE_ENDPOINTS, true)) {
                return;
            }
        }

        // A new write endpoint has to be taught here before it can be used.
        throw $this->logged(SharedApplicationException::notRecognised($method, $path), []);
    }

    /**
     * The path names a deployment only. Its owner is the site of Plane's own row, or the
     * application the caller proved with Coolify; without either the cancel is refused.
     */
    private function assertDeployment(string $deploymentUuid, ?Site $site, string $application): void
    {
        $owners = Site::withMail()->withTrashed()
            ->whereIn('id', Deployment::query()->where('coolify_deployment_uuid', $deploymentUuid)->select('site_id'))
            ->get();

        $foreign = $site instanceof Site && (
            $owners->contains(static fn (Site $owner): bool => ! $owner->is($site))
            || ($application !== '' && ! in_array($application, $this->applicationsOf($site), true))
        );

        if ($foreign || ($owners->isEmpty() && $application === '')) {
            throw $this->logged(SharedApplicationException::unknownDeployment($deploymentUuid), [
                'coolify_deployment_uuid' => $deploymentUuid,
                'site_id' => $site?->getKey(),
            ]);
        }

        foreach ($owners as $owner) {
            $this->assertSite($owner);
        }

        if ($application !== '') {
            $this->assertApplication($application, $site);
        }
    }

    /**
     * @return list<string>
     */
    private function applicationsOf(Site $site): array
    {
        return $this->values(Site::withMail()->withTrashed()->toBase()->where('id', $site->getKey())->value('coolify_app_uuid'));
    }

    private function siteRefusal(Site $site): ?SharedApplicationException
    {
        $stored = $site->exists
            ? Site::withMail()->withTrashed()->toBase()->where('id', $site->getKey())->first(['app_instance_id', 'coolify_app_uuid'])
            : null;

        $instanceIds = $this->values($site->getAttributes()['app_instance_id'] ?? null, $stored->app_instance_id ?? null);
        $uuids = $this->values($site->getAttributes()['coolify_app_uuid'] ?? null, $stored->coolify_app_uuid ?? null);

        $pool = AppInstance::query()->whereIn('id', $instanceIds)->get()->first(static fn (AppInstance $instance): bool => $instance->isPool());
        if ($pool instanceof AppInstance) {
            return SharedApplicationException::pooledSite($site, $pool);
        }

        foreach ($uuids as $uuid) {
            $refusal = $this->applicationRefusal($uuid, $site);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $others = $instanceIds === [] ? collect() : $this->names(
            Site::withMail()->withTrashed()->whereIn('app_instance_id', $instanceIds)->whereKeyNot($site->getKey())->get(['id', 'name']),
        );

        return $others->isEmpty()
            ? null
            : SharedApplicationException::sharedApplication([(string) $site->name, ...$others->all()]);
    }

    private function applicationRefusal(string $uuid, ?Site $site): ?SharedApplicationException
    {
        $instance = AppInstance::query()->where('coolify_uuid', $uuid)->first();
        if ($instance instanceof AppInstance && $instance->isPool()) {
            return SharedApplicationException::poolApplication($instance);
        }

        $holders = Site::withMail()->withTrashed()->where('coolify_app_uuid', $uuid)->get(['id', 'name']);
        $others = $site instanceof Site ? $holders->reject(static fn (Site $holder): bool => $holder->is($site)) : $holders->slice(1);

        if ($others->isNotEmpty()) {
            return SharedApplicationException::sharedApplication($this->names($holders)->all());
        }

        // Caller unknown, one holder: that site may still be in a pool.
        return $site === null && $holders->isNotEmpty() ? $this->siteRefusal($holders->first()) : null;
    }

    /**
     * @param  iterable<int, Site>  $sites
     * @return Collection<int, string>
     */
    private function names(iterable $sites): Collection
    {
        return collect($sites)->map(static fn (Site $site): string => (string) $site->name)->sort()->values();
    }

    /**
     * @return list<string>
     */
    private function values(mixed ...$values): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $values))));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logged(SharedApplicationException $refusal, array $context): SharedApplicationException
    {
        Log::warning('coolify.shared_application_refused', $context + ['reason' => $refusal->getMessage()]);

        return $refusal;
    }
}
