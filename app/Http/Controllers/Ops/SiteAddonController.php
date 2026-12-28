<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\HandlesSiteCatalogItem;
use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Services\SitePackages\ModuleCatalog;
use App\Services\SitePackages\Money;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementRefused;
use App\Services\SitePackages\SiteLimits;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paid add-ons: extra modules and limit increments on top of a site package
 * (docs/modules/site-packages.md). Everyone reads; only Super Admin writes.
 */
class SiteAddonController extends Controller
{
    use HandlesSiteCatalogItem;

    public function __construct(private readonly SiteAgreementManager $agreements) {}

    public function index(Request $request): View|JsonResponse
    {
        $addons = SiteAddon::query()->withCount('agreementAddons')->orderBy('sort')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'type' => 'status',
                'message' => '',
                'addons' => $addons->map(self::present(...))->all(),
            ]);
        }

        return view('ops.site-packages.addons.index', [
            'addons' => $addons,
            'packageCount' => SitePackage::query()->count(),
            'canManage' => $request->user()?->can('ops.packages') ?? false,
        ]);
    }

    public function create(): View
    {
        $this->authorize('ops.packages');

        return view('ops.site-packages.addons.create', [
            'addon' => new SiteAddon(['currency' => 'TRY', 'is_active' => true, 'modules' => [], 'limits' => [], 'sort' => (int) SiteAddon::query()->max('sort') + 10]),
            'canManage' => true,
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        $addon = new SiteAddon;
        $this->fill($addon, $this->validated($request, null));
        if (! $this->addsSomething($addon)) {
            return $this->refuseEmpty($request);
        }
        $this->agreements->saveCatalogItem($addon);
        $this->auditItem($addon, $request, 'site_addon.created', null, $this->snapshot($addon));

        return $this->answer($request, route('ops.site-addons.edit', $addon), $this->savedMessage(0), ['addon' => self::present($addon)]);
    }

    public function edit(Request $request, SiteAddon $siteAddon): View
    {
        return view('ops.site-packages.addons.edit', [
            'addon' => $siteAddon->loadCount('agreementAddons'),
            'missing' => ModuleCatalog::missingRequirements($siteAddon->moduleSlugs(), array_fill_keys(array_keys($siteAddon->moduleLimits()), [$siteAddon->slug])),
            'canManage' => $request->user()?->can('ops.packages') ?? false,
        ]);
    }

    public function update(Request $request, SiteAddon $siteAddon): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        $before = $this->snapshot($siteAddon);
        $this->fill($siteAddon, $this->validated($request, $siteAddon));
        if (! $this->addsSomething($siteAddon)) {
            return $this->refuseEmpty($request);
        }
        try {
            $sites = $this->agreements->saveCatalogItem($siteAddon);
        } catch (SiteAgreementRefused $refused) {
            return $this->refuseField($request, 'exclusive_group', (string) __('site_packages.errors.group_in_use', ['reason' => $refused->getMessage()]));
        }
        $this->auditItem($siteAddon, $request, 'site_addon.updated', $before, $this->snapshot($siteAddon) + ['sites_pushed' => $sites]);

        return $this->answer($request, route('ops.site-addons.edit', $siteAddon), $this->savedMessage($sites), ['addon' => self::present($siteAddon)]);
    }

    public function destroy(Request $request, SiteAddon $siteAddon): JsonResponse|RedirectResponse
    {
        $this->authorize('ops.packages');

        if (! $this->agreements->deleteCatalogItem($siteAddon, $request->user(), $request->ip())) {
            return $this->refuse($request, (string) __('site_packages.errors.addon_in_use'));
        }

        return $this->answer($request, route('ops.site-addons.index'), (string) __('site_packages.flash.deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(SiteAddon $addon): array
    {
        return [
            'id' => $addon->id,
            'slug' => $addon->slug,
            'name' => $addon->name,
            'description' => $addon->description,
            'modules' => $addon->moduleSlugs(),
            // Added per unit.
            'limits' => (object) $addon->limitSteps(),
            'module_limits' => (object) $addon->moduleLimits(),
            // null = no price set
            'price_setup' => $addon->price_setup,
            // true = the fee starts at price_setup; the amount is agreed per site
            'price_setup_from' => $addon->price_setup_from,
            'price_monthly' => $addon->price_monthly,
            'price_yearly' => $addon->price_yearly,
            'currency' => $addon->currency,
            'exclusive_group' => $addon->exclusive_group,
            'is_internal' => $addon->is_internal,
            'is_active' => $addon->is_active,
            'sites' => $addon->getAttribute('agreement_addons_count') ?? $addon->agreementAddons()->count(),
            // The package has to bring these.
            'needs_modules' => array_keys(ModuleCatalog::missingRequirements($addon->moduleSlugs(), array_fill_keys(array_keys($addon->moduleLimits()), [$addon->slug]))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?SiteAddon $addon): array
    {
        return $request->validate($this->commonRules() + [
            'slug' => ['required', 'string', 'regex:'.SiteLimits::MODULE_PATTERN, Rule::unique('site_addons', 'slug')->ignore($addon?->id)],
            'is_internal' => ['sometimes', 'boolean'],
            'price_setup' => [
                Rule::requiredIf(fn (): bool => $request->boolean('price_setup_from', $addon->price_setup_from ?? false) && ($request->has('price_setup') || $addon?->price_setup === null)),
                'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT,
            ],
            'price_setup_from' => ['sometimes', 'boolean'],
            'exclusive_group' => ['sometimes', 'nullable', 'string', 'regex:'.SiteLimits::MODULE_PATTERN],
            'limits' => ['nullable', 'array:'.implode(',', SiteLimits::keys())],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:'.SiteLimits::MAX],
        ], [], __('site_packages.fields'));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function fill(SiteAddon $addon, array $validated): void
    {
        $addon->fill([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'description' => $validated['description'] ?? null,
            'modules' => $this->modulesFrom($validated),
            'module_limits' => $this->moduleLimitsFrom($validated, $addon),
            'price_setup' => array_key_exists('price_setup', $validated) ? $validated['price_setup'] : $addon->price_setup,
            'price_setup_from' => (bool) ($validated['price_setup_from'] ?? $addon->price_setup_from ?? false),
            'price_monthly' => $validated['price_monthly'] ?? null,
            'price_yearly' => $validated['price_yearly'] ?? null,
            'currency' => strtoupper((string) $validated['currency']),
            'exclusive_group' => array_key_exists('exclusive_group', $validated) ? $validated['exclusive_group'] : $addon->exclusive_group,
            'is_internal' => (bool) ($validated['is_internal'] ?? $addon->is_internal ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? $addon->is_active ?? true),
            'sort' => (int) ($validated['sort'] ?? $addon->sort ?? 0),
        ]);

        $limits = array_filter(array_map(intval(...), (array) ($validated['limits'] ?? [])), static fn (int $step): bool => $step > 0);
        $addon->limits = $limits;
        // Same steps in another order are not a change.
        $addon->limits = $addon->limitSteps();
    }

    private function addsSomething(SiteAddon $addon): bool
    {
        return $addon->moduleSlugs() !== [] || $addon->limitSteps() !== [] || $addon->moduleLimits() !== [];
    }

    private function refuseEmpty(Request $request): JsonResponse|RedirectResponse
    {
        return $this->refuseField($request, 'modules', (string) __('site_packages.errors.addon_empty'));
    }

    private function refuseField(Request $request, string $field, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['ok' => false, 'type' => 'validation_error', 'message' => $message, 'errors' => [$field => [$message]]], 422)
            : back()->withInput()->withErrors([$field => $message]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SiteAddon $addon): array
    {
        return $addon->only($addon->getFillable());
    }
}
