<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\SitePackageRequest;
use App\Rules\SelectableSitePackage;
use App\Services\SitePackages\Money;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SiteAgreementPricing;
use App\Services\SitePackages\SiteAgreementRefused;
use App\Services\SitePackages\SiteEntitlements;
use App\Services\SitePackages\SiteEntitlementsAgent;
use App\Services\SitePackages\SiteUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Site detail → Overview → Package card (and MCP get_site_agreement, set_site_package,
 * add_site_addon, remove_site_addon, update_site_agreement, push_site_entitlements,
 * get_site_usage). Terms are Super Admin only (SitePolicy::manageAgreement); pushing
 * the saved state again needs ops write. Audit rows are written by SiteAgreementManager.
 */
class SiteAgreementController extends Controller
{
    public function __construct(
        private readonly SiteAgreementManager $agreements,
        private readonly SiteEntitlementsAgent $agent,
    ) {}

    public function show(Site $site): JsonResponse
    {
        $this->authorize('view', $site);

        return response()->json(['ok' => true, 'type' => 'status', 'message' => ''] + self::payload($site));
    }

    /** Package card, re-read after each change so the page itself never reloads. */
    public function panel(Request $request, Site $site): Response
    {
        $this->authorize('view', $site);

        return response()->view('ops.sites._package_body', self::cardData($request, $site));
    }

    public function usage(Site $site): JsonResponse
    {
        $this->authorize('view', $site);

        return response()->json(['ok' => true, 'type' => 'status', 'message' => ''] + self::usagePayload($site));
    }

    /** Give the site a package or change the package and any of the terms. */
    public function store(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('manageAgreement', $site);

        $current = $site->agreement?->site_package_id;
        $validated = $request->validate([
            'site_package_id' => ['required', 'string', new SelectableSitePackage($request->user(), $current)],
            ...$this->termRules($request, $site),
        ], ['site_package_id.required' => SelectableSitePackage::requiredMessage($request->user())] + self::termMessages(), __('site_packages.fields'));

        $package = SitePackage::findByRef($validated['site_package_id']);
        unset($validated['site_package_id']);
        $agreement = $this->agreements->save($site, $package, $validated, $request->user(), $request->ip());

        return $this->saved($request, $site, $agreement);
    }

    /** Terms only; the fields left out stay as they are. */
    public function update(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('manageAgreement', $site);

        if (! ($site->agreement?->isAssigned() ?? false)) {
            return $this->fail($request, $site, (string) __('site_packages.errors.no_agreement'));
        }

        $validated = $request->validate($this->termRules($request, $site), self::termMessages(), __('site_packages.fields'));
        $agreement = $this->agreements->save($site, null, $validated, $request->user(), $request->ip());

        return $this->saved($request, $site, $agreement);
    }

    public function destroy(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('manageAgreement', $site);

        if (! $this->agreements->clear($site, $request->user(), $request->ip())) {
            return $this->fail($request, $site, (string) __('site_packages.errors.no_agreement'));
        }

        return $this->done($request, $site, (string) __('site_packages.flash.agreement_removed'));
    }

    /** Add an add-on or change its quantity / unit price. */
    public function storeAddon(Request $request, Site $site, SiteAddon $siteAddon): JsonResponse|RedirectResponse
    {
        $this->authorize('manageAgreement', $site);

        $validated = $request->validate([
            'quantity' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'unit_price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT],
            'setup_price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT],
        ], [], __('site_packages.fields'));

        $attached = $site->agreement?->addons()->where('site_addon_id', $siteAddon->id)->exists() ?? false;
        if (! $siteAddon->is_active && ! $attached) {
            return $this->fail($request, $site, (string) __('site_packages.errors.addon_inactive', ['name' => $siteAddon->name]));
        }

        try {
            $saved = $this->agreements->saveAddon($site, $siteAddon, $validated, $request->user(), $request->ip());
        } catch (SiteAgreementRefused $refused) {
            return $this->fail($request, $site, $refused->getMessage());
        }
        if (! $saved) {
            return $this->fail($request, $site, (string) __('site_packages.errors.no_agreement'));
        }

        return $this->done($request, $site, (string) __('site_packages.flash.addon_saved', ['name' => $siteAddon->name]));
    }

    public function destroyAddon(Request $request, Site $site, SiteAddon $siteAddon): JsonResponse|RedirectResponse
    {
        $this->authorize('manageAgreement', $site);

        if (! $this->agreements->removeAddon($site, $siteAddon, $request->user(), $request->ip())) {
            return $this->fail($request, $site, (string) __('site_packages.errors.addon_not_attached', ['name' => $siteAddon->name]));
        }

        return $this->done($request, $site, (string) __('site_packages.flash.addon_removed', ['name' => $siteAddon->name]));
    }

    /** Send the saved state to the CMS now. */
    public function push(Request $request, Site $site): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $site);

        if (! $site->agreement instanceof SiteAgreement) {
            return $this->fail($request, $site, (string) __('site_packages.errors.no_agreement'));
        }

        // push() re-reads the agreement and leaves the fresh row on the site.
        $ok = $this->agent->push($site);

        // The CMS holds a newer revision (Plane was restored from a backup): the Super Admin's
        // push moves past it, so what Plane shows is what the site gets.
        if ($ok === false && $site->agreement->push_error === 'stale_revision' && $request->user()?->can('manageAgreement', $site)) {
            $remote = $this->agent->remoteRevision($site);
            if ($remote !== null) {
                $this->agreements->raiseRevisionAbove($site->agreement, $remote);
                $ok = $this->agent->push($site);
            }
        }

        if ($ok === null) {
            return $this->fail($request, $site, (string) __('site_packages.push_errors.in_progress'), 409);
        }

        $agreement = $site->agreement;
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $ok ? 'site.entitlements.pushed' : 'site.entitlements.push_failed',
            'before' => null,
            'after' => ['revision' => $agreement->revision, 'error' => $agreement->push_error],
            'ip' => $request->ip(),
        ]);

        return $ok
            ? $this->done($request, $site, (string) __('site_packages.flash.pushed'))
            : $this->fail($request, $site, (string) __('site_packages.flash.push_failed', ['reason' => self::pushErrorLabel($agreement->push_error)]));
    }

    /**
     * Everything the card shows; also used by the first render of the site page.
     *
     * @return array<string, mixed>
     */
    public static function cardData(Request $request, Site $site): array
    {
        $user = $request->user();
        $agreement = $site->agreement()->with(['package', 'addons.addon'])->first();
        $site->setRelation('agreement', $agreement);
        $entitlements = SiteEntitlements::forSite($site);
        $canManage = $user?->can('manageAgreement', $site) ?? false;
        $attached = $agreement?->addons->pluck('site_addon_id')->all() ?? [];

        return [
            'site' => $site,
            'agreement' => $agreement,
            'entitlements' => $entitlements,
            'pricing' => $agreement instanceof SiteAgreement ? SiteAgreementPricing::for($agreement) : null,
            'usageRows' => SiteUsage::rows($site, $entitlements),
            'hasUsage' => $site->reportedUsage() !== null,
            'missingRequirements' => $entitlements?->missingRequirements() ?? [],
            'openRequest' => SitePackageRequest::query()->where('site_id', $site->id)->waiting()->first(),
            'pushErrorLabel' => $agreement?->push_error === null ? null : self::pushErrorLabel($agreement->push_error),
            'canManageAgreement' => $canManage,
            'canPushEntitlements' => $user?->can('update', $site) ?? false,
            'packageOptions' => $canManage
                ? SitePackage::selectableBy($user)->when(
                    $agreement?->package !== null,
                    fn ($options) => $options->push($agreement?->package)->unique('id')->sortBy('sort')->values(),
                )
                : collect(),
            'addonOptions' => $canManage && $entitlements !== null
                ? SiteAddon::query()->where('is_active', true)->whereNotIn('id', $attached)->orderBy('sort')->orderBy('name')->get()
                : collect(),
            // Group => the add-on the site has of it; the others of the group cannot be added.
            'takenGroups' => $agreement?->addons->filter(fn ($row): bool => $row->addon?->exclusive_group !== null)
                ->mapWithKeys(fn ($row): array => [$row->addon->exclusive_group => $row->addon->name])->all() ?? [],
        ];
    }

    public static function pushErrorLabel(?string $error): string
    {
        if ($error === null || $error === '') {
            return (string) __('site_packages.push_errors.unknown');
        }

        $key = str_starts_with($error, 'http_') && $error !== 'http_error' ? 'http_status' : explode(':', $error)[0];
        $label = __('site_packages.push_errors.'.$key, ['status' => substr($error, 5)]);
        if (! is_string($label) || $label === 'site_packages.push_errors.'.$key) {
            return $error;
        }

        $detail = trim(explode(':', $error, 2)[1] ?? '');

        return $detail === '' ? $label : $label.' '.$detail;
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(Site $site): array
    {
        $agreement = $site->agreement()->with(['package', 'addons.addon'])->first();
        $site->setRelation('agreement', $agreement);
        $entitlements = SiteEntitlements::forSite($site);

        return [
            'agreement' => ! $agreement instanceof SiteAgreement || $entitlements === null ? null : [
                'package' => ['id' => $entitlements->package->id, 'slug' => $entitlements->package->slug, 'name' => $entitlements->package->name],
                'mode' => $agreement->mode,
                'period' => $agreement->period,
                'package_price' => $agreement->package_price,
                'discount_type' => $agreement->discount_type,
                'discount_value' => $agreement->discount_value,
                'starts_at' => $agreement->starts_at?->toDateString(),
                // Shown only; nothing is switched off on this date.
                'ends_at' => $agreement->ends_at?->toDateString(),
                'note' => $agreement->note,
                'addons' => $agreement->addons->map(fn ($row): array => [
                    'slug' => $row->addon?->slug,
                    'name' => $row->addon?->name,
                    'quantity' => $row->quantity,
                    'unit_price' => $row->unit_price,
                    'setup_price' => $row->setup_price,
                ])->values()->all(),
                // total null + complete false = a price is missing (`missing`), not zero.
                'pricing' => SiteAgreementPricing::for($agreement),
            ],
            'entitlements' => $entitlements === null ? null : [
                'all_modules' => $entitlements->allModules,
                'modules' => $entitlements->modules,
                'limits' => $entitlements->limits,
                'module_limits' => (object) $entitlements->moduleLimits,
                'missing_requirements' => (object) $entitlements->missingRequirements(),
            ],
            'push' => ! $agreement instanceof SiteAgreement ? null : [
                'state' => $agreement->pushState(),
                'revision' => $agreement->revision,
                'pushed_revision' => $agreement->pushed_revision,
                'pushed_at' => $agreement->pushed_at?->toIso8601String(),
                'error' => $agreement->push_error,
                'cms' => $site->reportedEntitlements(),
            ],
        ] + self::usagePayload($site);
    }

    /**
     * @return array<string, mixed>
     */
    private static function usagePayload(Site $site): array
    {
        return [
            // null = this CMS does not report usage (older version, or no health yet).
            'usage' => $site->reportedUsage() === null ? null : SiteUsage::rows($site, SiteEntitlements::forSite($site)),
            'custom_pages' => $site->reportedUsage()['custom_pages'] ?? null,
            'usage_at' => $site->reportedUsage() === null ? null : $site->last_health_at?->toIso8601String(),
        ];
    }

    /** Saved; the message names the special prices that went back to the list price. */
    private function saved(Request $request, Site $site, SiteAgreement $agreement): JsonResponse|RedirectResponse
    {
        $message = trim(__('site_packages.flash.agreement_saved').' '.self::resetSentence($agreement->resetPrices));

        return $this->done($request, $site, $message, ['reset_to_list_price' => $agreement->resetPrices]);
    }

    /**
     * Names the special prices that go back to the list price; '' when none does.
     *
     * @param  list<array{field: string, addon?: string, value: string}>  $resets
     */
    public static function resetSentence(array $resets): string
    {
        return $resets === [] ? '' : (string) __('site_packages.flash.prices_reset', ['list' => implode(', ', array_map(
            static fn (array $reset): string => trim(($reset['addon'] ?? '').' '.__('site_packages.reset_fields.'.$reset['field']))
                .' ('.number_format((float) $reset['value'], 2, ',', '.').')',
            $resets,
        ))]);
    }

    /**
     * @return array<string, string>
     */
    private static function termMessages(): array
    {
        return [
            'starts_at.before_or_equal' => (string) __('site_packages.errors.dates_order'),
            'ends_at.after_or_equal' => (string) __('site_packages.errors.dates_order'),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function termRules(Request $request, Site $site): array
    {
        $type = $request->input('discount_type', $site->agreement->discount_type ?? SiteAgreement::DISCOUNT_NONE);
        // A discount needs its number; switching the type alone must not reuse the old one.
        $value = match (true) {
            $type === SiteAgreement::DISCOUNT_PERCENT => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:100'],
            $type === SiteAgreement::DISCOUNT_FIXED => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.Money::MAX_AMOUNT],
            default => ['nullable'],
        };

        $storedEnd = $site->agreement?->ends_at?->toDateString();

        return [
            'mode' => ['sometimes', 'required', Rule::in(SiteAgreement::MODES)],
            'period' => ['sometimes', 'required', Rule::in(SiteAgreement::PERIODS)],
            'package_price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT],
            'discount_type' => ['sometimes', 'required', Rule::in(SiteAgreement::DISCOUNTS)],
            'discount_value' => $request->has('discount_type') || $request->has('discount_value') ? $value : ['sometimes'],
            // Sent alone, the start is checked against the end the agreement already has.
            'starts_at' => ['sometimes', 'nullable', 'date_format:Y-m-d', ...($storedEnd === null || $request->has('ends_at') ? [] : ['before_or_equal:'.$storedEnd])],
            'ends_at' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$this->startDate($request, $site)],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    private function startDate(Request $request, Site $site): string
    {
        $start = match (true) {
            $request->has('starts_at') => $request->input('starts_at'),
            $site->agreement?->isAssigned() ?? false => $site->agreement->starts_at?->toDateString(),
            // A new agreement starts today.
            default => now()->toDateString(),
        };

        return is_string($start) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $start) === 1 ? $start : '2000-01-01';
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function done(Request $request, Site $site, string $message, array $extra = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'type' => 'status', 'message' => $message] + $extra + self::payload($site));
        }

        return redirect()->to(route('ops.sites.show', $site).'#overview')->with('status', $message);
    }

    private function fail(Request $request, Site $site, string $message, int $status = 422): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'type' => $status === 409 ? 'push_in_progress' : 'error', 'message' => $message], $status);
        }

        return redirect()->to(route('ops.sites.show', $site).'#overview')->with('error', $message);
    }
}
