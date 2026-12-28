<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use App\Models\SiteAddon;
use App\Services\SeoPro\ProviderException;
use App\Services\SeoPro\ProviderRegistry;
use App\Services\SeoPro\SeoPro;
use App\Services\SeoPro\SeoProIncome;
use App\Services\SeoPro\SeoProLedger;
use App\Services\SitePackages\SiteEntitlements;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Provider keys, the daily cap and the use of the paid SEO measurements (docs/modules/seo-pro.md). */
class SeoProSettingsController extends Controller
{
    public function edit(Request $request, SeoProLedger $ledger): View
    {
        $this->authorize('ops.write');

        $settings = SeoProSetting::current();
        $usage = array_map(static function (array $row) use ($settings): array {
            $limits = SeoPro::limits($row['site'] === null ? [] : SiteEntitlements::forSite($row['site'])->moduleLimits ?? []);
            $income = $row['site'] === null ? null : SeoProIncome::monthly($row['site']);
            $cost = $settings->kurus($row['cost_micros']);

            return $row + [
                'limits' => $limits,
                'worst_micros' => SeoPro::worstMonthMicros($limits['general'], $limits['live']),
                'cost_kurus' => $cost,
                'income_kurus' => $income,
                'profit_kurus' => $income === null || $cost === null ? null : $income - $cost,
            ];
        }, $ledger->month());

        $package = SeoPro::limits(SiteAddon::query()->where('slug', SeoPro::MODULE)->first()?->moduleLimits() ?? []);

        return view('ops.seo-pro.edit', [
            'package' => $package + ['worst_micros' => SeoPro::worstMonthMicros($package['general'], $package['live'])],
            'settings' => $settings,
            'providers' => SeoProProvider::everyone(),
            'spentToday' => $ledger->spentToday(),
            'usage' => $usage,
            'canEdit' => $request->user()?->can('ops.danger') ?? false,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');
        $data = $request->validate([
            'daily_cap_usd' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:1000'],
            'site_daily_cap_usd' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'lte:daily_cap_usd'],
            // Optional: blank clears it, a form without the field leaves it alone.
            'usd_try_rate' => ['nullable', 'numeric', 'decimal:0,4', 'min:1', 'max:10000'],
        ], ['site_daily_cap_usd.lte' => __('seo_pro.site_cap_too_high')], (array) __('seo_pro.fields'));

        $settings = SeoProSetting::current();
        $caps = static fn (): array => ['daily_cap_usd' => $settings->daily_cap_usd, 'site_daily_cap_usd' => $settings->site_daily_cap_usd, 'usd_try_rate' => $settings->usd_try_rate];
        $before = $caps();
        $settings->daily_cap_usd = (float) $data['daily_cap_usd'];
        $settings->site_daily_cap_usd = (float) $data['site_daily_cap_usd'];
        if (array_key_exists('usd_try_rate', $data)) {
            $settings->usd_try_rate = $data['usd_try_rate'] === null ? null : (float) $data['usd_try_rate'];
        }
        $settings->save();
        $this->audit($request, 'seo_pro.settings_updated', SeoProSetting::class, '1', $before, $caps());

        return $this->back('status', __('seo_pro.flash.cap_saved'));
    }

    public function provider(Request $request, string $provider): RedirectResponse
    {
        $this->authorize('ops.danger');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'login' => ['nullable', 'string', 'max:255', 'regex:/\A[\x21-\x7E]+\z/'],
            'secret' => ['nullable', 'string', 'max:500', 'regex:/\A[\x21-\x7E]+\z/'],
            'model' => ['nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\/@-]*\z/'],
        ], ['regex' => __('ops.invalid_format')], (array) __('seo_pro.fields'));

        $account = SeoProProvider::named($provider);
        $before = $account->auditSnapshot();
        $account->enabled = (bool) $data['enabled'];

        // Blank keeps the stored value; neither is ever echoed back.
        $changed = [];
        foreach ($provider === SeoProProvider::DATAFORSEO ? ['login', 'secret'] : ['secret'] as $field) {
            if (filled($data[$field] ?? null)) {
                $account->{$field} = $data[$field];
                $changed[] = $field;
            }
        }
        if ($account->isEngine()) {
            $model = $data['model'] ?? null;
            $account->model = $model === config('seo_pro.engines.'.$provider.'.model') ? null : ($model ?: null);
        }
        if ($changed !== [] || $account->isDirty('model')) {
            $account->forceFill(['checked_at' => null, 'last_error' => null, 'last_error_at' => null]);
        }
        $account->save();
        $this->audit($request, 'seo_pro.provider_updated', SeoProProvider::class, $provider, $before, $account->auditSnapshot() + ['changed' => $changed]);

        return $this->back('status', __('seo_pro.flash.saved', ['provider' => __('seo_pro.providers.'.$provider.'.name')]));
    }

    public function test(Request $request, string $provider, ProviderRegistry $registry): RedirectResponse
    {
        $this->authorize('ops.danger');
        $name = __('seo_pro.providers.'.$provider.'.name');
        $account = SeoProProvider::named($provider);
        if (! $account->hasSecret()) {
            return $this->back('error', __('seo_pro.flash.no_key', ['provider' => $name]));
        }

        $error = null;
        try {
            $registry->check($account)->check();
            $account->recordSuccess();
            $account->forceFill(['checked_at' => now()])->save();
        } catch (ProviderException $exception) {
            $error = $exception->error;
            $account->recordError($error);
        }
        $this->audit($request, 'seo_pro.provider_tested', SeoProProvider::class, $provider, [], ['provider' => $provider, 'result' => $error ?? 'ok']);

        return $error === null
            ? $this->back('status', __('seo_pro.flash.test_ok', ['provider' => $name]))
            : $this->back('error', $name.': '.self::errorText($error));
    }

    /** Text of a stored error code. */
    public static function errorText(string $code): string
    {
        $key = 'seo_pro.errors.'.$code;
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : (string) __('seo_pro.errors.other', ['code' => $code]);
    }

    private function back(string $level, mixed $text): RedirectResponse
    {
        return redirect()->route('ops.seo-pro.edit')->with($level, $text);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, string $type, string $id, array $before, array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $id,
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
