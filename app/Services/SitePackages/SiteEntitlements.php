<?php

namespace App\Services\SitePackages;

use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SiteAgreementAddon;
use App\Models\SitePackage;
use App\Support\PublicAppUrl;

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
     * Modules the set contains whose dependencies it does not, and modules it does not contain
     * although an add-on raises their limits: missing => needed by.
     *
     * @return array<string, list<string>>
     */
    public function missingRequirements(): array
    {
        if ($this->allModules) {
            return [];
        }
        $limits = [];
        foreach ($this->agreement->addons as $row) {
            foreach (array_keys($row->addon?->moduleLimits() ?? []) as $module) {
                $limits[$module][] = (string) $row->addon?->name;
            }
        }

        return ModuleCatalog::missingRequirements($this->modules, $limits);
    }

    /**
     * Body of POST /internal/control/v1/entitlements. An agreement without a
     * package clears the CMS back to "no package" under the next revision.
     *
     * @return array<string, mixed>
     */
    public static function body(SiteAgreement $agreement, ?Site $site = null): array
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
            // Where the CMS sends its package requests and as whom. Not part of the agreement:
            // a new address raises no revision (SiteEntitlementsDrift sends it).
            ...(self::connection($site ?? $agreement->site) ?? []),
        ];
    }

    /**
     * Plane's address and the site's id in Plane, both or neither. A CMS that does not report
     * `plane_connection` refuses unknown fields, so it never gets them; nor does anyone get an
     * address that is not a plain https root.
     *
     * @return array{plane_base_url: string, plane_site_id: string}|null
     */
    public static function connection(?Site $site): ?array
    {
        $url = $site?->supportsPlaneConnection() === true ? PublicAppUrl::forAgents() : '';
        if (strlen($url) > 255 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $host !== '' && $url === 'https://'.$host.($port ? ':'.$port : '')
            ? ['plane_base_url' => $url, 'plane_site_id' => (string) $site->id]
            : null;
    }

    /**
     * What SiteEntitlementsAgent remembers of the connection in a body the CMS accepted.
     *
     * @param  array<string, mixed>|null  $fields  a body or connection()
     */
    public static function connectionHash(?array $fields): ?string
    {
        return isset($fields['plane_base_url'], $fields['plane_site_id'])
            ? hash('sha256', $fields['plane_base_url'].'|'.$fields['plane_site_id'])
            : null;
    }
}
