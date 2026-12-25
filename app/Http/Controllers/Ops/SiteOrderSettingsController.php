<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CloudflareSetting;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Models\Theme;
use App\Services\SiteOrders\SiteOrderReadiness;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The switch, the webhook secret and what is sold as a self-service site. */
class SiteOrderSettingsController extends Controller
{
    public function edit(): View
    {
        $this->authorize('ops.packages');
        $settings = SiteOrderSetting::current();

        return view('ops.site-orders.settings', [
            'settings' => $settings,
            'checks' => SiteOrderReadiness::checks($settings),
            'packages' => SitePackage::query()->where('is_active', true)->where('is_internal', false)->orderBy('sort')->orderBy('name')->get(),
            'themes' => Theme::query()->orderBy('name')->get(['id', 'theme_id', 'name']),
            'cloudflare' => CloudflareSetting::query()->orderBy('id')->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('ops.packages');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'webhook_secret' => ['nullable', 'string', 'min:'.SiteOrderSetting::SECRET_MIN, 'max:255', 'regex:/\A[\x21-\x7E]+\z/'],
            'base_domain' => ['required', 'string', 'max:190', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/'],
            'starter_theme_id' => ['nullable', 'string', Rule::exists('themes', 'theme_id')],
            'theme_ids' => ['nullable', 'array'],
            'theme_ids.*' => ['string', Rule::exists('themes', 'theme_id')],
            'package_ids' => ['nullable', 'array'],
            'package_ids.*' => ['string', Rule::exists('site_packages', 'id')->where(static fn ($query) => $query->where('is_internal', false))],
            'vat_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'support_email' => ['nullable', 'email:rfc', 'max:190'],
            'account_url' => ['nullable', 'url:https', 'max:255'],
            'cloudflare_setting_id' => ['nullable', Rule::exists('cloudflare_settings', 'id')],
        ], [], (array) __('site_orders.settings.fields'));

        $settings = SiteOrderSetting::current();
        $before = $settings->auditSnapshot();
        // Blank keeps the stored secret; it is never shown again.
        $secret = $data['webhook_secret'] ?? null;
        unset($data['webhook_secret']);
        $settings->fill([
            ...$data,
            'theme_ids' => array_values(array_unique($data['theme_ids'] ?? [])),
            'package_ids' => array_values(array_unique($data['package_ids'] ?? [])),
        ]);
        if (filled($secret)) {
            $settings->webhook_secret = $secret;
        }

        // Turned on only when an order can go all the way; a paid order must not get stuck on a missing setting.
        $missing = $settings->enabled && ! $before['enabled'] ? SiteOrderReadiness::missing($settings) : [];
        if ($missing !== []) {
            throw ValidationException::withMessages(['enabled' => __('site_orders.settings.not_ready', [
                'list' => implode(', ', array_map(static fn (string $key): string => (string) __('site_orders.settings.checks.'.$key), $missing)),
            ])]);
        }
        $settings->save();

        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => 'site_order.settings_updated',
            'subject_type' => SiteOrderSetting::class,
            'subject_id' => '1',
            'before' => $before,
            'after' => $settings->auditSnapshot() + ['secret_changed' => filled($secret)],
            'ip' => $request->ip(),
        ]);

        return redirect()->route('ops.site-orders.settings')->with('status', __('site_orders.flash.settings_saved'));
    }
}
