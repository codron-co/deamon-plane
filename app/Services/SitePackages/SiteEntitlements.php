<?php

namespace App\Services\SitePackages;

use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SiteAgreementAddon;
use App\Models\SitePackage;

/**
 * What a site may use: its package plus its add-ons. A null limit is unlimited
 * and stays unlimited whatever is added to it; modules are unique and sorted.
 *
 * body() is the signed request the CMS gets. It carries no price, discount,
 * period or note: that is between the customer and the owner.
 */
final class SiteEntitlements
{
    public const SCHEMA = 1;

    /**
     * @param  list<string>  $modules  empty when every module is allowed
     * @param  array<string, int|null>  $limits
     * @param  list<array{slug: string, name: string, quantity: int}>  $addons
     * @param  array<string, array<string, int|null>>  $moduleLimits
     */
    private function __construct(
        public readonly SiteAgreement $agreement,
        public readonly SitePackage $package,
        public readonly bool $allModules,
        public readonly array $modules,
        public readonly array $limits,
        public readonly array $addons,
        public readonly array $moduleLimits,
    ) {}

    /** null = no package on this site: Plane limits nothing and pushes nothing new. */
    public static function forSite(Site $site): ?self
    {
        $agreement = $site->agreement;

        return $agreement instanceof SiteAgreement ? self::forAgreement($agreement) : null;
    }

    public static function forAgreement(SiteAgreement $agreement): ?self
    {
        $agreement->loadMissing(['package', 'addons.addon']);
        $package = $agreement->package;
        if (! $package instanceof SitePackage) {
            return null;
        }

        $limits = $package->limits();
        $moduleLimits = $package->moduleLimits();
        $modules = $package->moduleSlugs();
        $addons = [];

        $rows = $agreement->addons->sortBy(fn (SiteAgreementAddon $row): string => (string) $row->addon?->slug);
        foreach ($rows as $row) {
            $addon = $row->addon;
            if ($addon === null) {
                continue;
            }

            $quantity = max(1, $row->quantity);
            array_push($modules, ...$addon->moduleSlugs());
            foreach ($addon->limitSteps() as $key => $step) {
                if ($limits[$key] !== null) {
                    $limits[$key] += $step * $quantity;
                }
            }
            $moduleLimits = ModuleLimits::add($moduleLimits, $addon->moduleLimits(), $quantity);
            $addons[] = ['slug' => $addon->slug, 'name' => $addon->name, 'quantity' => $quantity];
        }

        return new self(
            $agreement,
            $package,
            $package->all_modules,
            $package->all_modules ? [] : SiteLimits::cleanModules($modules),
            $limits,
            $addons,
            $moduleLimits,
        );
    }

    public function allowsModule(string $slug): bool
    {
        return $this->allModules || in_array($slug, $this->modules, true);
    }

    /**
     * Modules the set contains whose dependencies it does not: missing => needed by.
     *
     * @return array<string, list<string>>
     */
    public function missingRequirements(): array
    {
        return $this->allModules ? [] : ModuleCatalog::missingRequirements($this->modules);
    }

    /**
     * Body of POST /internal/control/v1/entitlements. An agreement without a
     * package clears the CMS back to "no package" under the next revision.
     *
     * @return array<string, mixed>
     */
    public static function body(SiteAgreement $agreement): array
    {
        $entitlements = self::forAgreement($agreement);
        if ($entitlements === null) {
            return ['schema' => self::SCHEMA, 'revision' => $agreement->revision, 'clear' => true];
        }

        return [
            'schema' => self::SCHEMA,
            'revision' => $agreement->revision,
            'mode' => $agreement->mode,
            'package' => ['slug' => $entitlements->package->slug, 'name' => $entitlements->package->name],
            'addons' => $entitlements->addons,
            'modules' => ['all' => $entitlements->allModules, 'slugs' => $entitlements->modules],
            'limits' => $entitlements->limits,
            // Optional in the contract: left out when there are none, never an empty list.
            ...($entitlements->moduleLimits === [] ? [] : ['module_limits' => (object) $entitlements->moduleLimits]),
        ];
    }
}
