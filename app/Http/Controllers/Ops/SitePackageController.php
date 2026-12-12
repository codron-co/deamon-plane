<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\HandlesSiteCatalogItem;
use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Services\SitePackages\ModuleCatalog;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteLimits;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Site packages: modules, limits and list prices (docs/modules/site-packages.md).
 * Everyone reads; only Super Admin writes (gate ops.packages).
 */
class SitePackageController extends Controller
{
    use HandlesSiteCatalogItem;

    public function __construct(private readonly SiteAgreementManager $agreements) {}

    public function index(Request $request): View|JsonResponse
    {
        $packages = SitePackage::query()->withCount('agreements')->orderBy('sort')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'type' => 'status',
                'message' => '',
                'packages' => $packages->map(self::present(...))->all(),
            ]);
        }

        return view('ops.site-packages.index', [
            'packages' => $packages,
            'addonCount' => SiteAddon::query()->count(),
            'canManage' => $request->user()?->can('ops.packages') ?? false,
        ]);
    }

    public function create(): View
    {
        $this->authorize('ops.packages');

        return view('ops.site-packages.create', [
            'package' => new SitePackage(['currency' => 'TRY', 'is_active' => true, 'modules' => [], 'sort' => (int) SitePackage::query()->max('sort') + 10]),
            'canManage' => true,
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        $package = new SitePackage;
        $this->fill($package, $this->validated($request, null));
        $this->agreements->saveCatalogItem($package);
        $this->auditItem($package, $request, 'site_package.created', null, $this->snapshot($package));

        return $this->answer($request, route('ops.site-packages.edit', $package), $this->savedMessage(0), ['package' => self::present($package)]);
    }

    public function edit(Request $request, SitePackage $sitePackage): View
    {
        return view('ops.site-packages.edit', [
            'package' => $sitePackage->loadCount('agreements'),
            'sites' => $sitePackage->agreements()->with('site')->get()->pluck('site')->filter()->sortBy('name'),
            'missing' => $sitePackage->all_modules ? [] : ModuleCatalog::missingRequirements($sitePackage->moduleSlugs()),
            'canManage' => $request->user()?->can('ops.packages') ?? false,
        ]);
    }

    public function update(Request $request, SitePackage $sitePackage): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        $before = $this->snapshot($sitePackage);
        $this->fill($sitePackage, $this->validated($request, $sitePackage));
        $sites = $this->agreements->saveCatalogItem($sitePackage);
        $this->auditItem($sitePackage, $request, 'site_package.updated', $before, $this->snapshot($sitePackage) + ['sites_pushed' => $sites]);

        return $this->answer($request, route('ops.site-packages.edit', $sitePackage), $this->savedMessage($sites), ['package' => self::present($sitePackage)]);
    }

    public function destroy(Request $request, SitePackage $sitePackage): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        if (! $this->agreements->deleteCatalogItem($sitePackage, $request->user(), $request->ip())) {
            return $this->refuse($request, (string) __('site_packages.errors.package_in_use'));
        }

        return $this->answer($request, route('ops.site-packages.index'), (string) __('site_packages.flash.deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(SitePackage $package): array
    {
        return [
            'id' => $package->id,
            'slug' => $package->slug,
            'name' => $package->name,
            'description' => $package->description,
            'all_modules' => $package->all_modules,
            'modules' => $package->moduleSlugs(),
            // null = unlimited
            'limits' => $package->limits(),
            // module => key => limit, null = unlimited
            'module_limits' => (object) $package->moduleLimits(),
            // null = no price set
            'price_monthly' => $package->price_monthly,
            'price_yearly' => $package->price_yearly,
            'currency' => $package->currency,
            'is_internal' => $package->is_internal,
            'is_active' => $package->is_active,
            'sites' => $package->getAttribute('agreements_count') ?? $package->agreements()->count(),
            'missing_requirements' => $package->all_modules ? [] : ModuleCatalog::missingRequirements($package->moduleSlugs()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?SitePackage $package): array
    {
        // An empty limit means unlimited, so leaving one out has to be an error, not a gift.
        $limits = array_fill_keys(array_values(SiteLimits::COLUMNS), ['present', 'nullable', 'integer', 'min:0', 'max:'.SiteLimits::MAX]);

        return $request->validate($this->commonRules() + $limits + [
            'slug' => ['required', 'string', 'regex:'.SiteLimits::MODULE_PATTERN, Rule::unique('site_packages', 'slug')->ignore($package?->id)],
            'all_modules' => ['sometimes', 'boolean'],
            'is_internal' => ['sometimes', 'boolean'],
        ], [], __('site_packages.fields'));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function fill(SitePackage $package, array $validated): void
    {
        $package->fill([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'description' => $validated['description'] ?? null,
            'all_modules' => (bool) ($validated['all_modules'] ?? $package->all_modules ?? false),
            'modules' => $this->modulesFrom($validated),
            'module_limits' => $this->moduleLimitsFrom($validated, $package),
            'price_monthly' => $validated['price_monthly'] ?? null,
            'price_yearly' => $validated['price_yearly'] ?? null,
            'currency' => strtoupper((string) $validated['currency']),
            'is_internal' => (bool) ($validated['is_internal'] ?? $package->is_internal ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? $package->is_active ?? true),
            'sort' => (int) ($validated['sort'] ?? $package->sort ?? 0),
        ]);

        foreach (SiteLimits::COLUMNS as $column) {
            $package->setAttribute($column, $validated[$column] === null ? null : (int) $validated[$column]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SitePackage $package): array
    {
        return $package->only($package->getFillable());
    }
}
