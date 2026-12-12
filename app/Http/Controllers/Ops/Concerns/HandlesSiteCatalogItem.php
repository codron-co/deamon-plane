<?php

namespace App\Http\Controllers\Ops\Concerns;

use App\Models\SiteAddon;
use App\Models\SitePackage;
use App\Services\SitePackages\SiteLimits;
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
            'modules.*' => ['string', 'max:64', 'regex:'.SiteLimits::MODULE_PATTERN],
            'extra_modules' => ['nullable', 'string', 'max:2000', 'regex:/\A[a-z0-9._,\s-]*\z/'],
            'price_monthly' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'price_yearly' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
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
        $extra = preg_split('/[\s,]+/', (string) ($validated['extra_modules'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);

        return SiteLimits::cleanModules([...(array) ($validated['modules'] ?? []), ...($extra === false ? [] : $extra)]);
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
