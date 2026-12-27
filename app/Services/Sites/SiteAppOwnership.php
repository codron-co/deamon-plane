<?php

namespace App\Services\Sites;

use App\Enums\AppInstanceKind;
use App\Enums\AppInstanceStatus;
use App\Models\AppInstance;
use App\Models\Site;
use App\Services\Sites\Runtime\TenantRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One Coolify application belongs to one site, and `app_instances` says so.
 *
 * Site::save() runs both halves in one transaction with the site row: assertAllowed()
 * refuses an application another site (archived included) or a pool holds, sync()
 * mirrors the site's uuid, slug and channel onto its dedicated row. Two saves racing
 * for one uuid meet the unique index on `app_instances.coolify_uuid`.
 *
 * Only a changed uuid or instance is checked: a site that shared its uuid before the
 * table existed can still be saved, and CoolifyAppGuard keeps it off Coolify.
 */
class SiteAppOwnership
{
    private const MIRRORED = ['kind', 'coolify_app_uuid', 'app_instance_id', 'channel', 'slug'];

    public function touches(Site $site): bool
    {
        return (! $site->exists || $site->isDirty(self::MIRRORED)) && $this->stored($site, 'kind') !== Site::KIND_MAIL;
    }

    /**
     * @throws SiteAppOwnershipException
     */
    public function assertAllowed(Site $site): void
    {
        if (! $site->isDirty(['coolify_app_uuid', 'app_instance_id', 'slug'])) {
            return;
        }

        $uuid = trim((string) $this->stored($site, 'coolify_app_uuid'));
        $instance = $this->instanceOf($site);

        if ($instance?->isPool()) {
            // The slug names the site's folder and record there; the pool takes 32 characters.
            if ($site->isDirty(['app_instance_id', 'slug']) && preg_match(TenantRecord::SLUG, (string) $this->stored($site, 'slug')) !== 1) {
                throw new SiteAppOwnershipException(__('coolify.errors.pool_slug', ['site' => $site->name, 'pool' => $instance->name]));
            }

            if ($uuid !== '') {
                throw new SiteAppOwnershipException(__('coolify.errors.pooled_site_has_app', ['site' => $site->name, 'pool' => $instance->name]));
            }

            return;
        }

        if ($instance instanceof AppInstance && $site->isDirty('app_instance_id')) {
            $other = $this->otherSites($site)->where('app_instance_id', $instance->id)->first();
            if ($other instanceof Site) {
                throw $this->taken((string) $other->name);
            }
        }

        if ($uuid === '' || ! $site->isDirty(['coolify_app_uuid', 'app_instance_id'])) {
            return;
        }

        $other = $this->otherSites($site)->where('coolify_app_uuid', $uuid)->first();
        if ($other instanceof Site) {
            throw $this->taken((string) $other->name);
        }

        $holder = AppInstance::query()
            ->where('coolify_uuid', $uuid)
            ->when($instance instanceof AppInstance, static fn ($query) => $query->whereKeyNot($instance?->id))
            ->first();
        if ($holder instanceof AppInstance) {
            throw $this->taken($holder->name);
        }
    }

    /**
     * Runs after the site row is written, inside the same transaction.
     *
     * @throws SiteAppOwnershipException
     */
    public function sync(Site $site): void
    {
        $instance = $this->instanceOf($site);
        if ($instance?->isPool()) {
            return;
        }

        $uuid = trim((string) $this->stored($site, 'coolify_app_uuid'));
        $shared = $uuid !== '' && ($this->otherSites($site)->where('coolify_app_uuid', $uuid)->exists() || $this->poolOwns($uuid));
        $previous = $instance?->conflict_uuid;

        $instance ??= new AppInstance(['kind' => AppInstanceKind::Dedicated]);
        $instance->fill([
            'name' => (string) $this->stored($site, 'slug'),
            'channel' => $this->stored($site, 'channel'),
            'coolify_uuid' => $uuid === '' || $shared ? null : $uuid,
            'conflict_uuid' => $shared ? $uuid : null,
            'status' => match (true) {
                $uuid === '' => AppInstanceStatus::Pending,
                $shared => AppInstanceStatus::Conflict,
                default => AppInstanceStatus::Active,
            },
        ]);

        try {
            $instance->save();
        } catch (UniqueConstraintViolationException $exception) {
            throw new SiteAppOwnershipException(__('coolify.errors.app_taken', ['holder' => $uuid]), 0, $exception);
        }

        if ($this->stored($site, 'app_instance_id') !== $instance->id) {
            // Not a second model save: the caller's wasChanged() must keep describing its own change.
            Site::withMail()->withTrashed()->toBase()->where('id', $site->getKey())->update(['app_instance_id' => $instance->id]);
            $site->setAttribute('app_instance_id', $instance->id)->syncOriginalAttribute('app_instance_id');
        }

        if ($previous !== null && $previous !== $uuid) {
            $this->settle($previous);
        }
    }

    /**
     * The purged site's own row. A pool's row stays.
     */
    public function forget(Site $site): void
    {
        $id = $site->getAttributes()['app_instance_id'] ?? null;
        if ($id === null) {
            return;
        }

        $instance = AppInstance::query()->find($id);
        if (! $instance instanceof AppInstance || $instance->isPool() || $this->otherSites($site)->where('app_instance_id', $id)->exists()) {
            return;
        }

        $conflict = $instance->conflict_uuid;
        $instance->delete();

        if ($conflict !== null) {
            $this->settle($conflict);
        }
    }

    /**
     * Records that do not say what their site's row says, by `name`, `site` and `record`.
     * A shared uuid is no drift: it belongs in `conflict_uuid`.
     *
     * @return list<array{name: string, site: string, record: string}>
     */
    public function drift(): array
    {
        $sites = Site::withTrashed()->orderBy('slug')->get(['id', 'slug', 'coolify_app_uuid', 'app_instance_id']);
        $instances = AppInstance::query()->get()->keyBy('id');
        $pools = $instances->filter(static fn (AppInstance $instance): bool => $instance->isPool());
        $holders = $sites->countBy(static fn (Site $site): string => trim((string) $site->coolify_app_uuid));
        $drift = [];

        foreach ($sites as $site) {
            $instance = $instances->get($site->app_instance_id);
            if (! $instance instanceof AppInstance) {
                continue;
            }

            $uuid = trim((string) $site->coolify_app_uuid);
            if ($instance->isPool()) {
                $record = $uuid === '' ? null : 'pool:'.$instance->coolify_uuid;
            } else {
                $shared = $uuid !== '' && ($holders->get($uuid) > 1 || $pools->contains('coolify_uuid', $uuid));
                $recorded = $shared ? $instance->conflict_uuid : $instance->coolify_uuid;
                $leftover = $shared ? $instance->coolify_uuid : $instance->conflict_uuid;
                $record = (string) $recorded === $uuid && $leftover === null ? null : (string) ($instance->coolify_uuid ?? $instance->conflict_uuid);
            }

            if ($record !== null) {
                $drift[] = ['name' => (string) $site->slug, 'site' => $uuid ?: '-', 'record' => $record ?: '-'];
            }
        }

        foreach ($instances->except($sites->pluck('app_instance_id')->filter()->all()) as $orphan) {
            if (! $orphan->isPool() && filled($orphan->coolify_uuid)) {
                $drift[] = ['name' => $orphan->name, 'site' => '-', 'record' => (string) $orphan->coolify_uuid];
            }
        }

        return $drift;
    }

    /**
     * Makes every record say what its site's row says. All or nothing.
     *
     * Records let go of a uuid that is no longer theirs before any site claims one, so
     * two sites that swapped applications can be repaired in either order.
     *
     * @throws SiteAppOwnershipException
     */
    public function repair(): void
    {
        DB::transaction(function (): void {
            $uuids = Site::withTrashed()->whereNotNull('app_instance_id')->lockForUpdate()->pluck('coolify_app_uuid', 'app_instance_id')
                ->map(static fn (mixed $uuid): string => trim((string) $uuid));

            $stale = AppInstance::query()->where('kind', AppInstanceKind::Dedicated->value)->whereNotNull('coolify_uuid')->get()
                ->reject(static fn (AppInstance $instance): bool => $uuids->get($instance->id) === $instance->coolify_uuid);
            AppInstance::query()->whereKey($stale->modelKeys())->update(['coolify_uuid' => null, 'status' => AppInstanceStatus::Pending->value]);

            foreach (Site::withTrashed()->lazyById(200) as $site) {
                $this->sync($site);
            }
        });
    }

    private function poolOwns(string $uuid): bool
    {
        return AppInstance::query()->where('kind', AppInstanceKind::Pool->value)->where('coolify_uuid', $uuid)->exists();
    }

    /**
     * When one site is left on a uuid that was shared, it becomes the owner.
     */
    private function settle(string $uuid): void
    {
        $holders = Site::withMail()->withTrashed()->where('coolify_app_uuid', $uuid)->limit(2)->get(['id', 'app_instance_id']);
        if ($holders->count() !== 1 || $this->poolOwns($uuid)) {
            return;
        }

        AppInstance::query()
            ->whereKey($holders->first()?->app_instance_id)
            ->where('status', AppInstanceStatus::Conflict->value)
            ->update(['coolify_uuid' => $uuid, 'conflict_uuid' => null, 'status' => AppInstanceStatus::Active->value]);
    }

    private function instanceOf(Site $site): ?AppInstance
    {
        $id = $this->stored($site, 'app_instance_id');
        if (blank($id)) {
            return null;
        }

        return AppInstance::query()->find($id)
            ?? throw new LogicException('Site points at an app instance that does not exist.');
    }

    /**
     * The model's value, or the row's when the model was loaded without the column.
     */
    private function stored(Site $site, string $column): mixed
    {
        return array_key_exists($column, $site->getAttributes()) || ! $site->exists
            ? $site->getAttribute($column)
            : Site::withMail()->withTrashed()->toBase()->where('id', $site->getKey())->value($column);
    }

    /**
     * @return Builder<Site>
     */
    private function otherSites(Site $site): Builder
    {
        return Site::withMail()->withTrashed()->when($site->exists, static fn ($query) => $query->whereKeyNot($site->getKey()));
    }

    private function taken(string $holder): SiteAppOwnershipException
    {
        return new SiteAppOwnershipException(__('coolify.errors.app_taken', ['holder' => $holder]));
    }
}
