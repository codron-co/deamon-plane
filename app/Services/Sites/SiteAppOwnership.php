<?php

namespace App\Services\Sites;

use App\Enums\AppInstanceKind;
use App\Enums\AppInstanceStatus;
use App\Models\AppInstance;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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
        return ! $site->isMailOnly() && (! $site->exists || $site->isDirty(self::MIRRORED));
    }

    /**
     * @throws SiteAppOwnershipException
     */
    public function assertAllowed(Site $site): void
    {
        if (! $site->isDirty(['coolify_app_uuid', 'app_instance_id'])) {
            return;
        }

        $uuid = trim((string) $site->coolify_app_uuid);
        $instance = $this->instanceOf($site);

        if ($instance?->isPool()) {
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

        if ($uuid === '') {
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
        $shared = $uuid !== '' && $this->otherSites($site)->where('coolify_app_uuid', $uuid)->exists();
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
     * When one site is left on a uuid that was shared, it becomes the owner.
     */
    private function settle(string $uuid): void
    {
        $holders = Site::withMail()->withTrashed()->where('coolify_app_uuid', $uuid)->limit(2)->get(['id', 'app_instance_id']);
        if ($holders->count() !== 1) {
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
