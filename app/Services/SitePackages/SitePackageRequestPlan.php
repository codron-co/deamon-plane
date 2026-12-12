<?php

namespace App\Services\SitePackages;

use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;

/**
 * What approving a request would do, worked out from the agreement and the catalog as
 * they are now: the agreement before and after, special prices that go back to the list
 * price, modules and limits that change, and reasons it cannot be applied.
 *
 * The user decides on this; token() ties the decision to it, so an agreement, price or
 * receipt that changed in the meantime is shown again instead of being applied unseen.
 */
final class SitePackageRequestPlan
{
    public const MAX_QUANTITY = 10000;

    /**
     * @param  SitePackage|null  $package  null = the request asks for add-ons only
     * @param  array<string, int>  $steps  add-on id => units to add
     * @param  SiteAgreement|null  $now  null = the site has no package
     * @param  list<array{field: string, addon?: string, value: string}>  $resets
     * @param  list<string>  $blockers
     */
    private function __construct(
        public readonly SitePackageRequest $request,
        public readonly ?SitePackage $package,
        public readonly array $steps,
        public readonly ?SiteAgreement $now,
        public readonly ?SiteAgreement $after,
        public readonly array $resets,
        public readonly array $blockers,
    ) {}

    public static function for(SitePackageRequest $request): self
    {
        $request->loadMissing('site');
        $site = $request->site;
        $now = SiteAgreement::query()->with(['package', 'addons.addon'])->where('site_id', $request->site_id)->first();
        $now = $now?->isAssigned() ? $now : null;
        $package = $request->site_package_id === null ? null : SitePackage::query()->find($request->site_package_id);
        $addons = SiteAddon::query()->whereKey(array_column($request->addons, 'id'))->get()->keyBy('id');

        $blockers = [];
        if ($site === null || $site->trashed()) {
            $blockers[] = (string) __('site_package_requests.blockers.site');
        }
        if ($request->package_slug !== null && ($package === null || (! $package->is_active && $package->id !== $now?->site_package_id))) {
            $blockers[] = (string) __('site_package_requests.blockers.item', ['name' => $request->package_name]);
        }
        if ($request->package_slug === null && $now === null) {
            $blockers[] = (string) __('site_package_requests.blockers.no_agreement');
        }

        $steps = [];
        foreach ($request->addons as $row) {
            $addon = $addons->get($row['id']);
            $has = (int) $now?->addons->firstWhere('site_addon_id', $row['id'])?->quantity;
            if ($addon === null || (! $addon->is_active && $has === 0)) {
                $blockers[] = (string) __('site_package_requests.blockers.item', ['name' => $row['name']]);

                continue;
            }
            if ($has + $row['quantity'] > self::MAX_QUANTITY) {
                $blockers[] = (string) __('site_package_requests.blockers.quantity', ['name' => $row['name'], 'max' => self::MAX_QUANTITY]);
            }
            $steps[$addon->id] = $row['quantity'];
        }

        $after = null;
        $resets = [];
        if ($site !== null && ($package !== null || $now !== null)) {
            [$after, $resets] = SiteAgreementManager::preview(
                $site,
                $now,
                ['period' => $request->period] + ($package === null ? [] : ['site_package_id' => $package->id]),
                $steps,
            );
        }

        return new self($request, $package, $steps, $now, $after, $resets, $blockers);
    }

    public function token(): string
    {
        return substr(hash('sha256', (string) json_encode([
            $this->request->id,
            $this->request->receipt_sha256,
            $this->now === null ? null : [$this->now->mode, ...self::describe($this->now)],
            $this->after === null ? null : self::describe($this->after),
            $this->resets,
        ])), 0, 32);
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(SiteAgreement $agreement): array
    {
        return [
            'package' => $agreement->package === null ? null : ['slug' => $agreement->package->slug, 'name' => $agreement->package->name],
            'period' => $agreement->period,
            'addons' => $agreement->addons
                ->filter(static fn ($row): bool => $row->addon !== null)
                ->map(static fn ($row): array => ['slug' => $row->addon->slug, 'name' => $row->addon->name, 'quantity' => $row->quantity])
                ->sortBy('slug')->values()->all(),
            'pricing' => SiteAgreementPricing::for($agreement),
        ];
    }

    /**
     * Add-ons of both sides, one row each.
     *
     * @return list<array{name: string, now: int, after: int}>
     */
    public function addonRows(): array
    {
        $rows = [];
        foreach (['now' => $this->now, 'after' => $this->after] as $side => $agreement) {
            foreach ($agreement->addons ?? [] as $row) {
                if ($row->addon !== null) {
                    $rows[$row->addon->slug] ??= ['name' => $row->addon->name, 'now' => 0, 'after' => 0];
                    $rows[$row->addon->slug][$side] = $row->quantity;
                }
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    /**
     * Limits that change; null = unlimited.
     *
     * @return array<string, array{now: int|null, after: int|null}>
     */
    public function limitChanges(): array
    {
        $now = $this->now === null ? null : SiteEntitlements::forAgreement($this->now);
        $after = $this->after === null ? null : SiteEntitlements::forAgreement($this->after);
        if ($now === null || $after === null) {
            return [];
        }

        $changes = [];
        foreach ($after->limits as $key => $limit) {
            if ($limit !== $now->limits[$key]) {
                $changes[$key] = ['now' => $now->limits[$key], 'after' => $limit];
            }
        }

        return $changes;
    }

    /**
     * Modules the site has now and would lose: a smaller package. Empty when nothing is lost.
     *
     * @return list<string>
     */
    public function lostModules(): array
    {
        $now = $this->now === null ? null : SiteEntitlements::forAgreement($this->now);
        $after = $this->after === null ? null : SiteEntitlements::forAgreement($this->after);
        if ($now === null || $after === null || $after->allModules) {
            return [];
        }

        return array_values(array_diff($now->allModules ? array_keys(ModuleCatalog::all()) : $now->modules, $after->modules));
    }
}
