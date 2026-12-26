<?php

namespace App\Services\SitePackages;

use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use Illuminate\Support\Collection;

/**
 * What approving a request would do, worked out from the agreement and the catalog as
 * they are now: the agreement before and after, special prices that go back to the list
 * price, modules and limits that change, and reasons it cannot be applied.
 *
 * The user decides on this; token() ties the decision to it, so an agreement, price,
 * catalog item or receipt that changed in the meantime is shown again instead of being applied unseen.
 */
final class SitePackageRequestPlan
{
    public const MAX_QUANTITY = 10000;

    /**
     * @param  SitePackage|null  $package  null = the request asks for add-ons only
     * @param  array{period?: string}  $terms  agreement terms to write; none when only add-ons are asked
     * @param  array<string, int>  $steps  add-on id => units to add
     * @param  SiteAgreement|null  $now  null = the site has no package
     * @param  list<array{field: string, addon?: string, value: string}>  $resets
     * @param  list<array{name: string|null, then: array{price: string|null, currency: string|null, period: string, from?: true}, now: array{price: string|null, currency: string|null, period: string, from?: true}}>  $priceChanges
     * @param  list<string>  $blockers
     */
    private function __construct(
        public readonly SitePackageRequest $request,
        public readonly ?SitePackage $package,
        public readonly array $terms,
        public readonly array $steps,
        public readonly ?SiteAgreement $now,
        public readonly ?SiteAgreement $after,
        public readonly array $resets,
        public readonly array $priceChanges,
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

        $terms = $request->package_slug === null ? [] : ['period' => $request->period];
        $after = null;
        $resets = [];
        if ($site !== null && ($package !== null || $now !== null)) {
            [$after, $resets] = SiteAgreementManager::preview(
                $site,
                $now,
                $terms + ($package === null ? [] : ['site_package_id' => $package->id]),
                $steps,
            );
            if ($steps !== []) {
                $blockers = [...$blockers, ...ExclusiveAddons::problems($after->addons)];
            }
        }

        return new self(
            $request,
            $package,
            $terms,
            $steps,
            $now,
            $after,
            $resets,
            self::priceChangesOf($request, $package, $addons, $after->period ?? $request->period, $now),
            $blockers,
        );
    }

    /**
     * List prices the site saw that are different now: each asked item, then the total
     * (`name` null) when it is made of more than one unit, then setup fees (period `once`).
     * Price null = not set.
     *
     * @param  Collection<string, SiteAddon>  $addons
     * @return list<array{name: string|null, then: array{price: string|null, currency: string|null, period: string, from?: true}, now: array{price: string|null, currency: string|null, period: string, from?: true}}>
     */
    private static function priceChangesOf(SitePackageRequest $request, ?SitePackage $package, Collection $addons, string $period, ?SiteAgreement $agreement): array
    {
        $then = static fn (?string $price, ?string $currency): array => ['price' => $price, 'currency' => $currency, 'period' => $request->period];
        $now = static fn (?string $price, ?string $currency): array => ['price' => $price, 'currency' => $currency, 'period' => $period];

        $items = [];
        $wanted = [];
        if ($package !== null) {
            $items[] = ['name' => $request->package_name, 'then' => $then($request->package_price, $request->package_currency), 'now' => $now($package->priceFor($period), $package->currency)];
        }
        foreach ($request->addons as $row) {
            $addon = $addons->get($row['id']);
            if ($addon === null) {
                continue;
            }
            $items[] = ['name' => $row['name'], 'then' => $then($row['unit_price'], $row['currency']), 'now' => $now($addon->priceFor($period), $addon->currency)];
            $wanted[] = ['addon' => $addon, 'quantity' => $row['quantity']];
        }

        $changes = array_values(array_filter($items, self::priceDiffers(...)));
        $units = ($request->package_slug === null ? 0 : 1) + array_sum(array_column($request->addons, 'quantity'));
        $complete = count($items) === count($request->addons) + ($request->package_slug === null ? 0 : 1);
        if ($changes !== [] && $units > 1 && $complete) {
            $quote = SiteAgreementPricing::quote($package, $wanted, $period);
            $total = ['name' => null, 'then' => $then($request->total, $request->currency), 'now' => $now($quote['total'], $quote['currency'])];
            if (self::priceDiffers($total)) {
                $changes[] = $total;
            }
        }

        foreach ($request->addons as $row) {
            $addon = $addons->get($row['id']);
            // Requests from before setup fees do not have the key; an add-on the site has costs no second setup.
            if ($addon === null || ! array_key_exists('setup', $row) || $agreement?->addons->contains('site_addon_id', $row['id'])) {
                continue;
            }
            $once = static fn (?string $price, bool $from, string $currency): array => ['price' => $price, 'currency' => $currency, 'period' => 'once'] + ($price !== null && $from ? ['from' => true] : []);
            $setup = [
                'name' => $row['name'],
                'then' => $once($row['setup']['price'] ?? null, $row['setup']['from'] ?? false, (string) $row['currency']),
                'now' => $once($addon->price_setup, $addon->price_setup_from, $addon->currency),
            ];
            if (self::priceDiffers($setup)) {
                $changes[] = $setup;
            }
        }

        return $changes;
    }

    /**
     * @param  array{then: array{price: string|null, currency: string|null, period: string, from?: true}, now: array{price: string|null, currency: string|null, period: string, from?: true}}  $row
     */
    private static function priceDiffers(array $row): bool
    {
        // Without a price on both sides the currency and the period say nothing.
        return $row['then']['price'] !== $row['now']['price'] || ($row['now']['price'] !== null && $row['then'] !== $row['now']);
    }

    /**
     * "Liste fiyatı değişti: 28.500 → 34.500 TRY / yıl", one line per change with the total
     * first; empty when nothing changed. Brief = the total says it all when there is one,
     * except for setup fees, which are not in it.
     *
     * @return list<string>
     */
    public function priceLines(bool $brief = false): array
    {
        $lines = [];
        $total = array_filter($this->priceChanges, static fn (array $row): bool => $row['name'] === null);
        foreach ($this->priceChanges as $row) {
            if ($brief && $total !== [] && $row['name'] !== null && $row['now']['period'] !== 'once') {
                continue;
            }
            $line = (string) __('site_package_requests.detail.price_'.($row['name'] === null ? 'total' : 'item'), [
                'name' => $row['name'],
                'change' => self::priceChange($row['then'], $row['now']),
            ]);
            if ($row['name'] !== null) {
                $lines[] = $line;
            } else {
                array_unshift($lines, $line);
            }
        }

        return $lines;
    }

    /**
     * @param  array{price: string|null, currency: string|null, period: string, from?: true}  $then
     * @param  array{price: string|null, currency: string|null, period: string, from?: true}  $now
     */
    private static function priceChange(array $then, array $now): string
    {
        $unit = static fn (array $side): string => $side['currency'].' '.__('site_packages.card.per_'.match ($side['period']) {
            SiteAgreement::PERIOD_YEARLY => 'year',
            'once' => 'once',
            default => 'month',
        });
        $amount = static fn (array $side): string => match (true) {
            $side['price'] === null => mb_strtolower((string) __('site_packages.no_price')),
            isset($side['from']) => Money::setup($side['price'], true, (string) $side['currency']).' '.__('site_packages.card.per_once'),
            default => Money::short($side['price']).' '.$unit($side),
        };
        // The unit is written once when both sides have the same one.
        $same = $then['price'] !== null && $now['price'] !== null && ! isset($then['from']) && ! isset($now['from']) && $unit($then) === $unit($now);

        return ($same ? Money::short($then['price']) : $amount($then)).' → '.$amount($now);
    }

    /**
     * Special prices that go back to the list price and a fixed discount that ends, one line each.
     *
     * @return list<string>
     */
    public function resetLines(): array
    {
        return array_map(static fn (array $reset): string => (string) __('site_package_requests.detail.reset_'.$reset['field'], [
            'name' => $reset['addon'] ?? '',
            'amount' => Money::short($reset['value']),
        ]), $this->resets);
    }

    /**
     * Modules the new package leaves out, then what that means for the ones in use; empty when none.
     *
     * @return list<string>
     */
    public function lostLines(): array
    {
        $lost = $this->lostModules();

        return $lost === [] ? [] : [
            (string) __('site_package_requests.detail.lost', ['list' => ModuleCatalog::names($lost)]),
            (string) __('site_package_requests.detail.lost_'.$this->after?->mode),
        ];
    }

    public function token(): string
    {
        return substr(hash('sha256', (string) json_encode([
            $this->request->id,
            $this->request->receipt_sha256,
            $this->now === null ? null : [$this->now->mode, ...self::describe($this->now)],
            $this->after === null ? null : self::describe($this->after),
            $this->resets,
            $this->priceChanges,
            self::rights($this->now),
            self::rights($this->after),
        ])), 0, 32);
    }

    /**
     * What the CMS would be told to allow; a catalog edit changes it without a new price.
     *
     * @return array<int, mixed>|null
     */
    private static function rights(?SiteAgreement $agreement): ?array
    {
        $entitlements = $agreement === null ? null : SiteEntitlements::forAgreement($agreement);

        return $entitlements === null ? null : [$entitlements->allModules, $entitlements->modules, $entitlements->limits, $entitlements->moduleLimits];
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
