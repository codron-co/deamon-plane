<?php

namespace App\Services\SitePackages;

use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SitePackage;

/**
 * May this site turn these modules on? Only an enforced agreement refuses; the
 * answer names the packages and add-ons that would open them.
 */
final class SiteModuleGate
{
    /**
     * @param  list<string>  $slugs
     * @return array{message: string, modules: list<string>, package: string, packages: list<string>, addons: list<string>}|null null = allowed
     */
    public function refusal(Site $site, array $slugs): ?array
    {
        if ($slugs === [] || ! ($site->agreement?->isEnforced() ?? false)) {
            return null;
        }

        $entitlements = SiteEntitlements::forSite($site);
        if ($entitlements === null) {
            return null;
        }

        $blocked = array_values(array_filter($slugs, static fn (string $slug): bool => ! $entitlements->allowsModule($slug)));
        if ($blocked === []) {
            return null;
        }

        $packages = SitePackage::query()->where('is_active', true)->where('is_internal', false)->orderBy('sort')->get()
            ->filter(static fn (SitePackage $package): bool => array_filter($blocked, static fn (string $slug): bool => ! $package->allowsModule($slug)) === [])
            ->pluck('name')->values()->all();

        $addons = SiteAddon::query()->where('is_active', true)->orderBy('sort')->get()
            ->filter(static fn (SiteAddon $addon): bool => array_intersect($blocked, $addon->moduleSlugs()) !== [])
            ->pluck('name')->values()->all();

        $options = array_filter([
            $packages === [] ? null : __('site_packages.gate.packages', ['list' => implode(', ', $packages)]),
            $addons === [] ? null : __('site_packages.gate.addons', ['list' => implode(', ', $addons)]),
        ]);

        return [
            'message' => trim(__('site_packages.gate.blocked', [
                'modules' => ModuleCatalog::names($blocked),
                'package' => $entitlements->package->name,
            ]).' '.($options === [] ? __('site_packages.gate.none') : implode(' ', $options))),
            'modules' => $blocked,
            'package' => $entitlements->package->slug,
            'packages' => array_map('strval', $packages),
            'addons' => array_map('strval', $addons),
        ];
    }
}
