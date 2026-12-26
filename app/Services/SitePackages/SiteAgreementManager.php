<?php

namespace App\Services\SitePackages;

use App\Jobs\PushSiteEntitlementsJob;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SiteAgreementAddon;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use App\Models\User;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every write to packages, add-ons and agreements that a CMS has to hear about
 * goes through here: the change and the revision bump share one transaction,
 * the signed push is queued after it commits.
 *
 * The revision only grows when the body the CMS gets can change. A price, a
 * note or a discount is Plane's own record and wakes up no site.
 *
 * Lock order everywhere: site row, then package / add-on row, then agreement row(s), then
 * the package request (applyRequest).
 * The site row is there from the start, so two first assignments of one site wait for
 * each other instead of both inserting an agreement. A catalog edit has no site to lock
 * and starts at the package / add-on row; it never asks for a site row afterwards.
 */
class SiteAgreementManager
{
    /**
     * A catalog edit walks the agreements of a package while another site leaves it: the
     * database may end one of the two as a deadlock. Nothing is written then; run it again.
     */
    private const ATTEMPTS = 3;

    /** Agreement columns that end up in the CMS body. */
    private const ENTITLEMENT_FIELDS = ['site_package_id', 'mode'];

    /**
     * Give the site a package (or change the agreement it has). Only the passed
     * attributes change; a new agreement takes the model defaults for the rest.
     *
     * A special price was agreed for one package and one period. When either changes, a
     * special package price or fixed discount that is not passed, or is passed unchanged
     * (the form always sends what it shows), goes back to the list price; a new period
     * also clears the special unit prices of the add-ons. A percentage stays. What was
     * cleared is on `SiteAgreement::$resetPrices` and in the audit row.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(Site $site, ?SitePackage $package, array $attributes, ?User $actor, ?string $ip): SiteAgreement
    {
        [$agreement, $bumped] = DB::transaction(
            fn (): array => $this->write($site, $package, $attributes, [], $actor, $ip),
            self::ATTEMPTS,
        );

        $site->setRelation('agreement', $agreement);
        if ($bumped) {
            $this->dispatchPush([(string) $site->id]);
        }

        return $agreement;
    }

    /**
     * Apply a customer's package request and mark it approved, in one transaction: the
     * request row is locked and has to be waiting still, so a second click or another tab
     * finds it decided. The asked quantity is added to what the site has; mode, dates,
     * note and percentage stay, special prices follow the rule of save(). Add-ons alone
     * change neither the period nor a price.
     *
     * @param  string  $seen  SitePackageRequestPlan::token() of what the user decided on
     *
     * @throws SitePackageRequestRefused|SiteAgreementRefused nothing was written
     */
    public function applyRequest(SitePackageRequest $request, string $seen, User $actor, ?string $ip): SiteAgreement
    {
        $site = $request->site ?? throw SitePackageRequestRefused::because('closed');

        [$agreement, $bumped, $approved] = DB::transaction(function () use ($request, $site, $seen, $actor, $ip): array {
            self::lockSite($site);
            if ($request->site_package_id !== null) {
                SitePackage::query()->whereKey($request->site_package_id)->lockForUpdate()->first(['id']);
            }
            SiteAddon::query()->whereKey(array_column($request->addons, 'id'))->orderBy('id')->lockForUpdate()->get(['id']);
            SiteAgreement::query()->where('site_id', $site->id)->lockForUpdate()->first(['id']);
            $locked = SitePackageRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isWaiting()) {
                throw SitePackageRequestRefused::because('closed');
            }
            $plan = SitePackageRequestPlan::for($locked);
            if ($plan->blockers !== []) {
                throw SitePackageRequestRefused::blocked($plan->blockers);
            }
            if (! hash_equals($plan->token(), $seen)) {
                throw SitePackageRequestRefused::because('changed');
            }

            [$agreement, $bumped] = $this->write($site, $plan->package, $plan->terms, $plan->steps, $actor, $ip);

            $locked->forceFill([
                'status' => SitePackageRequest::STATUS_APPROVED,
                'open_site_id' => null,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ])->save();
            $this->audit($site, 'site.package_request.approved', null, [
                'request' => $locked->reference,
                'package' => $locked->package_slug,
                'period' => $agreement->period,
                'addons' => array_map(static fn (array $row): array => ['slug' => $row['slug'], 'quantity' => $row['quantity']], $locked->addons),
                'revision' => $agreement->revision,
            ], $actor, $ip);

            return [$agreement, $bumped, $locked];
        }, self::ATTEMPTS);

        $request->setRawAttributes($approved->getAttributes(), true);
        $site->setRelation('agreement', $agreement);
        if ($bumped) {
            $this->dispatchPush([(string) $site->id]);
        }

        return $agreement;
    }

    /**
     * What an agreement becomes with these terms and added quantities; nothing is stored.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, int>  $steps  add-on id => units to add
     * @return array{0: SiteAgreement, 1: list<array{field: string, addon?: string, value: string}>} agreement with relations, cleared prices
     */
    public static function preview(Site $site, ?SiteAgreement $agreement, array $attributes, array $steps): array
    {
        $assigned = $agreement instanceof SiteAgreement && $agreement->isAssigned();
        $agreement = $assigned ? clone $agreement : self::blankAgreement($site);
        $rows = $assigned ? $agreement->addons()->with('addon')->orderBy('id')->get() : new Collection;
        $reset = self::change($agreement, $rows, $attributes, $steps, $assigned);

        $agreement->unsetRelations();
        $agreement->load('package');
        $rows->loadMissing('addon');

        return [$agreement->setRelation('addons', $rows), $reset];
    }

    /**
     * Body of save() and applyRequest(); runs inside their transaction.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, int>  $steps  add-on id => units to add to what the site has
     * @return array{0: SiteAgreement, 1: bool} agreement, whether the CMS body changed
     */
    private function write(Site $site, ?SitePackage $package, array $attributes, array $steps, ?User $actor, ?string $ip): array
    {
        self::lockSite($site);
        if ($package instanceof SitePackage) {
            // Serializes with an edit of the package: its bump sees this row or this read sees its change.
            SitePackage::query()->whereKey($package->getKey())->lockForUpdate()->firstOrFail();
            $attributes['site_package_id'] = $package->getKey();
        }

        $agreement = SiteAgreement::query()->where('site_id', $site->id)->lockForUpdate()->first();
        $before = $agreement instanceof SiteAgreement && $agreement->isAssigned() ? self::snapshot($agreement) : null;
        $isNew = ! $agreement instanceof SiteAgreement;

        if ($isNew) {
            $agreement = self::blankAgreement($site);
            $agreement->forceFill(['revision' => 1]);
        } elseif ($before === null) {
            // A removed agreement starts over with clean terms; the revision goes on.
            $agreement->fill(self::blankTerms());
        }

        $rows = $isNew ? new Collection : $agreement->addons()->with('addon')->orderBy('id')->get();
        $reset = self::change($agreement, $rows, $attributes, $steps, $before !== null);
        if ($steps !== []) {
            ExclusiveAddons::check($rows->loadMissing('addon'));
        }

        $bumped = $isNew || $steps !== [] || $agreement->isDirty(self::ENTITLEMENT_FIELDS);
        if ($bumped && ! $isNew) {
            $agreement->forceFill(['revision' => $agreement->revision + 1]);
        }
        $agreement->save();
        $agreement->addons()->saveMany($rows);
        $agreement->unsetRelations();

        $after = self::snapshot($agreement);
        if ($before !== $after) {
            $this->audit(
                $site,
                $before === null ? 'site.agreement.assigned' : 'site.agreement.updated',
                $before,
                $after + ($reset === [] ? [] : ['reset_to_list_price' => $reset]),
                $actor,
                $ip,
            );
        }
        $agreement->resetPrices = $reset;

        return [$agreement, $bumped];
    }

    /**
     * Fill the terms, put special prices back where the rule of save() says so and add the
     * units. Changes the passed models only; the caller saves them (or shows them).
     *
     * @param  Collection<int, SiteAgreementAddon>  $rows
     * @param  array<string, mixed>  $attributes
     * @param  array<string, int>  $steps
     * @return list<array{field: string, addon?: string, value: string}>
     */
    private static function change(SiteAgreement $agreement, Collection $rows, array $attributes, array $steps, bool $assigned): array
    {
        $priceWas = $agreement->package_price;
        $fixedWas = $agreement->discount_type === SiteAgreement::DISCOUNT_FIXED ? $agreement->discount_value : null;

        $agreement->fill($attributes + ($assigned ? [] : ['starts_at' => now()->toDateString()]));
        if ($agreement->discount_type === SiteAgreement::DISCOUNT_NONE) {
            $agreement->discount_value = null;
        }

        $reset = $assigned ? self::resetPrices($agreement, $rows, $priceWas, $fixedWas) : [];

        foreach ($steps as $addonId => $units) {
            $row = $rows->firstWhere('site_addon_id', $addonId);
            if ($row === null) {
                $rows->push(new SiteAgreementAddon(['site_addon_id' => $addonId, 'quantity' => $units]));
            } else {
                $row->quantity += $units;
            }
        }

        return $reset;
    }

    /**
     * Take the package away. The row stays with no package so the revision can
     * never restart below what the CMS stored; the CMS gets `clear`.
     */
    public function clear(Site $site, ?User $actor, ?string $ip): bool
    {
        $agreement = DB::transaction(function () use ($site, $actor, $ip): ?SiteAgreement {
            self::lockSite($site);
            $agreement = SiteAgreement::query()->where('site_id', $site->id)->lockForUpdate()->first();
            if (! $agreement instanceof SiteAgreement || ! $agreement->isAssigned()) {
                return null;
            }

            $before = self::snapshot($agreement);
            $agreement->addons()->delete();
            $agreement->fill(self::blankTerms());
            $agreement->forceFill(['site_package_id' => null, 'revision' => $agreement->revision + 1])->save();
            $agreement->unsetRelations();
            $this->audit($site, 'site.agreement.removed', $before, null, $actor, $ip);

            return $agreement;
        }, self::ATTEMPTS);

        if ($agreement === null) {
            return false;
        }

        $site->setRelation('agreement', $agreement);
        $this->dispatchPush([(string) $site->id]);

        return true;
    }

    /**
     * Put an add-on on the agreement or change its quantity / prices.
     *
     * @param  array{quantity?: int, unit_price?: string|null, setup_price?: string|null}  $attributes
     *
     * @throws SiteAgreementRefused a second level of a group, or two units of one (ExclusiveAddons)
     */
    public function saveAddon(Site $site, SiteAddon $addon, array $attributes, ?User $actor, ?string $ip): bool
    {
        $bumped = DB::transaction(function () use ($site, $addon, $attributes, $actor, $ip): ?bool {
            self::lockSite($site);
            SiteAddon::query()->whereKey($addon->getKey())->lockForUpdate()->firstOrFail();
            $agreement = SiteAgreement::query()->where('site_id', $site->id)->lockForUpdate()->first();
            if (! $agreement instanceof SiteAgreement || ! $agreement->isAssigned()) {
                return null;
            }

            $before = self::snapshot($agreement);
            $row = $agreement->addons()->where('site_addon_id', $addon->getKey())->first()
                ?? $agreement->addons()->make(['site_addon_id' => $addon->getKey(), 'quantity' => 1]);
            $row->fill($attributes);
            $bump = ! $row->exists || $row->isDirty('quantity');
            // Read after the locks: an add-on that was added in the meantime is seen.
            ExclusiveAddons::check($agreement->addons()->with('addon')->whereKeyNot($row->getKey())->get()->push($row->load('addon')));
            $row->save();

            return $this->finish($site, $agreement, $before, $bump, $actor, $ip);
        }, self::ATTEMPTS);

        return $this->afterAddonChange($site, $bumped);
    }

    public function removeAddon(Site $site, SiteAddon $addon, ?User $actor, ?string $ip): bool
    {
        $bumped = DB::transaction(function () use ($site, $addon, $actor, $ip): ?bool {
            self::lockSite($site);
            $agreement = SiteAgreement::query()->where('site_id', $site->id)->lockForUpdate()->first();
            if (! $agreement instanceof SiteAgreement) {
                return null;
            }

            $before = self::snapshot($agreement);
            if ($agreement->addons()->where('site_addon_id', $addon->getKey())->delete() === 0) {
                return null;
            }

            return $this->finish($site, $agreement, $before, true, $actor, $ip);
        }, self::ATTEMPTS);

        return $this->afterAddonChange($site, $bumped);
    }

    /**
     * Save a package or add-on and bump every agreement that uses it when the
     * CMS body changes.
     *
     * @return int how many sites get a push
     *
     * @throws SiteAgreementRefused a site already has what the new exclusive group forbids
     */
    public function saveCatalogItem(SitePackage|SiteAddon $item): int
    {
        [$saved, $siteIds] = DB::transaction(function () use ($item): array {
            // A copy per attempt: a saved model counts as unchanged, and a second attempt would write nothing.
            $saved = clone $item;
            if ($saved->exists) {
                $saved->newQuery()->whereKey($saved->getKey())->lockForUpdate()->firstOrFail();
            }

            $changed = $saved->exists && self::entitlementsChanged($saved);
            $grouped = $saved instanceof SiteAddon && $saved->exists && $saved->exclusive_group !== null && $saved->isDirty('exclusive_group');
            $saved->save();
            if ($grouped) {
                self::checkGroup($saved);
            }
            if (! $changed) {
                return [$saved, []];
            }

            $agreements = SiteAgreement::query()->whereNotNull('site_package_id')->when(
                $saved instanceof SitePackage,
                fn ($query) => $query->where('site_package_id', $saved->getKey()),
                fn ($query) => $query->whereHas('addons', fn ($addons) => $addons->where('site_addon_id', $saved->getKey())),
            )->orderBy('id')->lockForUpdate()->get(['id', 'site_id']);

            if ($agreements->isEmpty()) {
                return [$saved, []];
            }

            SiteAgreement::query()->whereKey($agreements->modelKeys())->increment('revision');

            return [$saved, $agreements->pluck('site_id')->map(strval(...))->all()];
        }, self::ATTEMPTS);

        $item->exists = true;
        $item->setRawAttributes($saved->getAttributes(), true);
        $this->dispatchPush($siteIds);

        return count($siteIds);
    }

    /**
     * An add-on joined a group: no agreement may break the rule by that. Locking reads
     * throughout: an add-on that is being added right now is waited for and seen.
     */
    private static function checkGroup(SiteAddon $addon): void
    {
        $agreements = SiteAgreement::query()
            ->whereHas('addons', fn ($addons) => $addons->where('site_addon_id', $addon->getKey()))
            ->orderBy('id')->lockForUpdate()->pluck('id');
        $rows = SiteAgreementAddon::query()->whereIn('site_agreement_id', $agreements)->orderBy('id')->sharedLock()->get()
            ->load(['addon' => fn ($addons) => $addons->sharedLock()])
            ->filter(static fn (SiteAgreementAddon $row): bool => $row->addon?->exclusive_group === $addon->exclusive_group);

        foreach ($rows->groupBy('site_agreement_id') as $ofOneSite) {
            ExclusiveAddons::check($ofOneSite);
        }
    }

    /**
     * Delete a package or add-on no site uses. The usage check, the audit row and the
     * delete share the lock an assignment takes, so nobody can attach it in between.
     *
     * @return bool false = in use, nothing changed
     */
    public function deleteCatalogItem(SitePackage|SiteAddon $item, ?User $actor, ?string $ip): bool
    {
        return DB::transaction(function () use ($item, $actor, $ip): bool {
            /** @var SitePackage|SiteAddon $locked */
            $locked = $item->newQuery()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            if ($locked instanceof SitePackage ? $locked->agreements()->exists() : $locked->agreementAddons()->exists()) {
                return false;
            }

            $locked->auditLogs()->create([
                'actor_user_id' => $actor?->id,
                'action' => $locked instanceof SitePackage ? 'site_package.deleted' : 'site_addon.deleted',
                'before' => $locked->only($locked->getFillable()),
                'after' => null,
                'ip' => $ip,
            ]);
            $locked->delete();

            return true;
        }, self::ATTEMPTS);
    }

    /** Compared by value: MySQL's JSON type gives object keys back in its own order. */
    private static function entitlementsChanged(SitePackage|SiteAddon $item): bool
    {
        foreach ($item::ENTITLEMENT_FIELDS as $field) {
            if (! $item->isDirty($field)) {
                continue;
            }

            // Strict after sorting: null (unlimited) and 0 (none) are different limits.
            if (self::sorted($item->getAttribute($field)) !== self::sorted($item->getOriginal($field))) {
                return true;
            }
        }

        return false;
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(self::sorted(...), $value);
    }

    private static function lockSite(Site $site): void
    {
        Site::query()->withTrashed()->whereKey($site->getKey())->lockForUpdate()->firstOrFail(['id']);
    }

    /**
     * Put special prices back to the list price after the package or the period changed
     * (see save()). Expects the agreement filled but not saved yet; the caller saves the rows.
     *
     * @param  Collection<int, SiteAgreementAddon>  $rows
     * @return list<array{field: string, addon?: string, value: string}>
     */
    private static function resetPrices(SiteAgreement $agreement, Collection $rows, ?string $priceWas, ?string $fixedWas): array
    {
        $newPeriod = $agreement->isDirty('period');
        if (! $newPeriod && ! $agreement->isDirty('site_package_id')) {
            return [];
        }

        $reset = [];
        if ($priceWas !== null && $agreement->package_price === $priceWas) {
            $agreement->package_price = null;
            $reset[] = ['field' => 'package_price', 'value' => $priceWas];
        }
        if ($fixedWas !== null && $agreement->discount_type === SiteAgreement::DISCOUNT_FIXED && $agreement->discount_value === $fixedWas) {
            $agreement->fill(['discount_type' => SiteAgreement::DISCOUNT_NONE, 'discount_value' => null]);
            $reset[] = ['field' => 'discount_value', 'value' => $fixedWas];
        }
        if ($newPeriod) {
            foreach ($rows->whereNotNull('unit_price') as $row) {
                $reset[] = ['field' => 'unit_price', 'addon' => (string) $row->addon?->name, 'value' => (string) $row->unit_price];
                $row->unit_price = null;
            }
        }

        return $reset;
    }

    /**
     * Move past a revision the CMS already stored (Plane restored from a backup),
     * so the next push is accepted.
     */
    public function raiseRevisionAbove(SiteAgreement $agreement, int $revision): void
    {
        SiteAgreement::query()->whereKey($agreement->getKey())->where('revision', '<=', $revision)->update(['revision' => $revision + 1]);
        $agreement->refresh();
    }

    /**
     * Queue the push for live sites, spaced out: they all share one host. A site
     * that is not up yet gets it after its deploy (SiteSettingsAfterDeploy).
     *
     * @param  list<string>  $siteIds
     */
    public function dispatchPush(array $siteIds): void
    {
        if ($siteIds === []) {
            return;
        }

        $spacing = max(0, (int) config('ops.entitlements.push_spacing_seconds', 2));
        $live = Site::query()->whereKey($siteIds)->whereIn('status', TrustedAgentIpState::liveStatuses())->orderBy('id')->pluck('id');

        foreach ($live->values() as $index => $siteId) {
            $job = PushSiteEntitlementsJob::dispatch((string) $siteId)->afterCommit();
            if ($index > 0 && $spacing > 0) {
                $job->delay(now()->addSeconds($index * $spacing));
            }
        }
    }

    /**
     * Agreement for the audit log.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(SiteAgreement $agreement): array
    {
        $agreement->load(['package', 'addons.addon']);

        return [
            'package' => $agreement->package?->slug,
            'mode' => $agreement->mode,
            'period' => $agreement->period,
            'package_price' => $agreement->package_price,
            'discount_type' => $agreement->discount_type,
            'discount_value' => $agreement->discount_value,
            'starts_at' => $agreement->starts_at?->toDateString(),
            'ends_at' => $agreement->ends_at?->toDateString(),
            'note' => $agreement->note,
            'addons' => $agreement->addons->sortBy('addon.slug')->map(fn ($row): array => [
                'slug' => $row->addon?->slug,
                'quantity' => $row->quantity,
                'unit_price' => $row->unit_price,
                'setup_price' => $row->setup_price,
            ])->values()->all(),
            'revision' => $agreement->revision,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function finish(Site $site, SiteAgreement $agreement, array $before, bool $bump, ?User $actor, ?string $ip): bool
    {
        if ($bump) {
            $agreement->forceFill(['revision' => $agreement->revision + 1])->save();
        }

        $after = self::snapshot($agreement);
        if ($before !== $after) {
            $this->audit($site, 'site.agreement.addons_changed', $before, $after, $actor, $ip);
        }

        return $bump;
    }

    /** @param  bool|null  $bumped  null = nothing matched */
    private function afterAddonChange(Site $site, ?bool $bumped): bool
    {
        $site->unsetRelation('agreement');
        if ($bumped === true) {
            $this->dispatchPush([(string) $site->id]);
        }

        return $bumped !== null;
    }

    private static function blankAgreement(Site $site): SiteAgreement
    {
        return new SiteAgreement(['site_id' => $site->id, 'mode' => SiteAgreement::MODE_OBSERVE, 'period' => SiteAgreement::PERIOD_MONTHLY, 'discount_type' => SiteAgreement::DISCOUNT_NONE]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function blankTerms(): array
    {
        return [
            'mode' => SiteAgreement::MODE_OBSERVE,
            'period' => SiteAgreement::PERIOD_MONTHLY,
            'package_price' => null,
            'discount_type' => SiteAgreement::DISCOUNT_NONE,
            'discount_value' => null,
            'starts_at' => null,
            'ends_at' => null,
            'note' => null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(Site $site, string $action, ?array $before, ?array $after, ?User $actor, ?string $ip): void
    {
        $site->auditLogs()->create([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'ip' => $ip,
        ]);
    }
}
