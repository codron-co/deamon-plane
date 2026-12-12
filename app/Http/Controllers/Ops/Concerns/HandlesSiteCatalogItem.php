<?php

namespace App\Http\Controllers\Ops\Concerns;

use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Services\SitePackages\ModuleLimits;
use App\Services\SitePackages\Money;
use App\Services\SitePackages\SiteLimits;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Shared by the site package and add-on screens: module lists, audit rows and
 * JSON-or-redirect answers.
 */
trait HandlesSiteCatalogItem
{
    /**
     * Rules every catalog item has. The form posts checkboxes as `modules[]` and the
     * slugs Plane does not know by name as `extra_modules`.
     *
     * @return array<string, list<mixed>>
     */
    private function commonRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'modules' => ['nullable', 'array', 'max:200'],
            'modules.*' => ['string', 'regex:'.SiteLimits::MODULE_PATTERN],
            'extra_modules' => ['nullable', 'string', 'max:2000', static function (string $attribute, mixed $value, Closure $fail): void {
                $bad = array_filter(self::splitModules($value), static fn (string $slug): bool => preg_match(SiteLimits::MODULE_PATTERN, $slug) !== 1);
                if ($bad !== []) {
                    $fail((string) __('site_packages.errors.module_slugs', ['list' => mb_strimwidth(implode(', ', $bad), 0, 200, '…')]));
                }
            }],
            // Lines of text from the form, a map from MCP.
            'module_limits' => ['nullable', static function (string $attribute, mixed $value, Closure $fail): void {
                $parsed = is_string($value) ? ModuleLimits::parse($value) : ['limits' => $value, 'error' => null];
                $problem = $parsed['error'] ?? ModuleLimits::problem($parsed['limits']);
                if ($problem !== null) {
                    $fail($problem);
                }
            }],
            'price_monthly' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT],
            'price_yearly' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.Money::MAX_AMOUNT],
            'currency' => ['required', 'string', 'size:3', 'alpha:ascii'],
            'is_active' => ['sometimes', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return list<string>
     */
    private function modulesFrom(array $validated): array
    {
        return SiteLimits::cleanModules([...(array) ($validated['modules'] ?? []), ...self::splitModules($validated['extra_modules'] ?? '')]);
    }

    /**
     * @return list<string>
     */
    private static function splitModules(mixed $value): array
    {
        $slugs = is_string($value) ? preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : [];

        return $slugs === false ? [] : $slugs;
    }

    /**
     * What to store: null when there are none. Left out of the request = unchanged.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, array<string, int|null>>|null
     */
    private function moduleLimitsFrom(array $validated, SitePackage|SiteAddon $item): ?array
    {
        $value = array_key_exists('module_limits', $validated) ? $validated['module_limits'] : $item->module_limits;
        $limits = ModuleLimits::clean(is_string($value) ? ModuleLimits::parse($value)['limits'] : $value);

        return $limits === [] ? null : $limits;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function auditItem(SitePackage|SiteAddon $item, Request $request, string $action, ?array $before, ?array $after): void
    {
        $item->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }

    private function savedMessage(int $sites): string
    {
        return $sites > 0
            ? (string) trans_choice('site_packages.flash.saved_pushed', $sites, ['count' => $sites])
            : (string) __('site_packages.flash.saved');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function answer(Request $request, string $url, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'type' => 'status', 'message' => $message, 'redirect' => $url] + $data);
        }

        return redirect()->to($url)->with('status', $message);
    }

    private function refuse(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['ok' => false, 'type' => 'error', 'message' => $message], 422)
            : back()->with('error', $message);
    }
}
