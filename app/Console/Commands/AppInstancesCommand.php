<?php

namespace App\Console\Commands;

use App\Enums\AppInstanceKind;
use App\Models\AppInstance;
use App\Models\Site;
use App\Services\Sites\SiteAppOwnership;
use App\Services\Sites\SiteAppOwnershipException;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Pools, and what is wrong with the site ↔ application records.
 *
 * A site that shares its uuid can neither act on the application nor be purged.
 * --release takes the uuid off the site that should not have it: a Plane row only,
 * nothing is sent to Coolify and the application keeps running for the other site.
 */
class AppInstancesCommand extends Command
{
    protected $signature = 'ops:app-instances
        {--repair : create missing records and refresh stale ones}
        {--release= : slug of a site to take off a Coolify application it shares}';

    protected $description = 'List pools and sites that share a Coolify application';

    public function handle(SiteAppOwnership $ownership): int
    {
        $release = trim((string) $this->option('release'));
        if ($release !== '' && ! $this->release($release)) {
            return self::FAILURE;
        }

        if ($this->option('repair')) {
            try {
                $ownership->repair();
            } catch (SiteAppOwnershipException $exception) {
                $this->error('REPAIR stopped, nothing was changed: '.$exception->getMessage());

                return self::FAILURE;
            }
        }

        foreach (AppInstance::query()->where('kind', AppInstanceKind::Pool->value)->withCount('sites')->orderBy('name')->get() as $pool) {
            $this->line("POOL {$pool->name} channel=".($pool->channel->value ?? '-')." app={$pool->coolify_uuid} status={$pool->status->value} sites={$pool->sites_count}");
        }

        $shared = $this->shared();
        foreach ($shared as $uuid => $sites) {
            $this->error('SHARED '.$uuid.' '.$sites->map(static fn (Site $site): string => $site->slug.($site->trashed() ? ' (archived)' : ''))->implode(', '));
        }

        // A site on a pool's application is in no SHARED line when it is the only site there.
        $conflicts = AppInstance::query()->whereNotNull('conflict_uuid')->whereNotIn('conflict_uuid', $shared->keys())->orderBy('name')->get();
        foreach ($conflicts as $instance) {
            $this->error("CONFLICT {$instance->name} {$instance->conflict_uuid}");
        }

        $drift = $ownership->drift();
        foreach ($drift as $row) {
            $this->error("DRIFT {$row['name']} site={$row['site']} record={$row['record']}");
        }

        $missing = Site::withTrashed()->whereNull('app_instance_id')->count();
        if ($missing > 0) {
            $this->error("MISSING {$missing} site(s) without a record; run with --repair");
        }

        if ($shared->isEmpty() && $conflicts->isEmpty() && $drift === [] && $missing === 0) {
            $this->line('OK every site has its own record and application');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }

    private function release(string $slug): bool
    {
        $site = Site::withTrashed()->where('slug', $slug)->first();
        $uuid = trim((string) $site?->coolify_app_uuid);

        if (! $site instanceof Site || $uuid === '' || ! $this->shared()->has($uuid)) {
            $this->error('Site not found, or it does not share its Coolify application.');

            return false;
        }

        $site->coolify_app_uuid = null;
        $site->save();
        $site->auditLogs()->create([
            'actor_user_id' => null,
            'action' => 'site.shared_app_released',
            'before' => ['coolify_app_uuid' => $uuid],
            'after' => ['coolify_app_uuid' => null],
            'ip' => null,
        ]);
        $this->line("RELEASED {$slug} from {$uuid}");

        return true;
    }

    /**
     * @return Collection<string, Collection<int, Site>>
     */
    private function shared(): Collection
    {
        return collect(Site::withTrashed()
            ->whereNotNull('coolify_app_uuid')
            ->where('coolify_app_uuid', '!=', '')
            ->orderBy('slug')
            ->get(['id', 'slug', 'coolify_app_uuid', 'deleted_at'])
            ->all())
            ->groupBy(static fn (Site $site): string => trim((string) $site->coolify_app_uuid))
            ->filter(static fn (Collection $sites): bool => $sites->count() > 1);
    }
}
