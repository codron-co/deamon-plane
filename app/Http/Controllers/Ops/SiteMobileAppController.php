<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\PushCredential;
use App\Models\PushDailyCount;
use App\Models\Site;
use App\Models\SiteMobileApp;
use App\Services\SiteApps\SiteAppConfigurer;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Site detail → Altyapı → "Mobil uygulama" (docs/modules/push-gateway.md). Only a Super Admin changes it. */
class SiteMobileAppController extends Controller
{
    private const KEYS = [
        'apns_production_key' => ['apns_production_credential_id', PushCredential::KIND_APNS, 'production'],
        'apns_sandbox_key' => ['apns_sandbox_credential_id', PushCredential::KIND_APNS, 'sandbox'],
        'fcm_key' => ['fcm_credential_id', PushCredential::KIND_FCM, null],
    ];

    /** JSON for MCP `get_site_app`. */
    public function show(Site $site): JsonResponse
    {
        $this->authorize('view', $site);
        $app = SiteMobileApp::forSite($site);

        return response()->json([
            'ok' => true,
            'registered' => $app->exists,
            'app' => $app->summary(),
            'cms' => [
                'state' => $app->pushState(),
                'configured_at' => $app->configured_at?->toIso8601String(),
                'error' => $app->configure_error,
                'message' => $app->configure_error === null ? null : SiteAppConfigurer::errorText($app->configure_error),
            ],
            'last_7_days' => PushDailyCount::summary((string) $site->id),
        ]);
    }

    /** Fields that are not sent stay as they are; an empty one is cleared. */
    public function update(Request $request, Site $site, SiteAppConfigurer $configurer): RedirectResponse
    {
        $this->authorize('ops.danger');

        $app = SiteMobileApp::forSite($site);
        $before = $app->exists ? $app->summary() : null;
        $app->fill($this->validated($request, $site, $app));
        $app->save();
        // The key relations may still be the ones from before the change.
        $app->unsetRelations();

        $shared = $request->boolean('allow_shared');
        $this->audit($request, $site, 'site.app.updated', $before, $app->summary() + [
            'allow_shared' => $shared,
            'shared_with' => $shared ? self::sitesWithTheSameApp($app) : [],
        ]);

        return $this->pushed($site, $app, $configurer, 'saved');
    }

    /** Sends the record to the site again. */
    public function push(Request $request, Site $site, SiteAppConfigurer $configurer): RedirectResponse
    {
        $this->authorize('ops.danger');

        $app = SiteMobileApp::forSite($site);
        if (! $app->exists) {
            return $this->back($site)->with('error', __('site_app.flash.not_registered'));
        }

        return $this->pushed($site, $app, $configurer, 'pushed');
    }

    private function pushed(Site $site, SiteMobileApp $app, SiteAppConfigurer $configurer, string $flash): RedirectResponse
    {
        return $configurer->push($site, $app)
            ? $this->back($site)->with('status', __('site_app.flash.'.$flash))
            : $this->back($site)->with('warning', __('site_app.flash.'.$flash.'_not_accepted', ['reason' => SiteAppConfigurer::errorText((string) $app->configure_error)]));
    }

    /** @return array<string, mixed> columns that change */
    private function validated(Request $request, Site $site, SiteMobileApp $app): array
    {
        $input = $request->only([
            'ios_bundle_id', 'apple_team_id', 'android_package', 'android_sha256', 'supported_tabs', 'push_enabled', 'allow_shared', ...array_keys(self::KEYS),
        ]);
        foreach (['ios_bundle_id', 'apple_team_id', 'android_package'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]) ?: null;
            }
        }
        if (is_string($input['apple_team_id'] ?? null)) {
            $input['apple_team_id'] = strtoupper($input['apple_team_id']);
        }
        if (array_key_exists('android_sha256', $input)) {
            $input['android_sha256'] = self::fingerprints($input['android_sha256']);
        }
        if (array_key_exists('supported_tabs', $input)) {
            // The form always posts one empty value, so clearing every box is a change too.
            $input['supported_tabs'] = array_values(array_filter((array) $input['supported_tabs'], filled(...)));
        }

        $teamId = array_key_exists('apple_team_id', $input) ? $input['apple_team_id'] : $app->apple_team_id;
        // A team id that is not one gets its own message; the keys are not compared with it.
        $teamId = is_string($teamId) && preg_match('/^[A-Z0-9]{10}$/D', $teamId) === 1 ? $teamId : null;
        $rules = [
            'ios_bundle_id' => ['nullable', 'string', 'max:155', 'regex:/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/D', $this->notShared($request, $app, $site, 'ios_bundle_id')],
            'apple_team_id' => ['nullable', 'string', 'regex:/^[A-Z0-9]{10}$/D'],
            'android_package' => ['nullable', 'string', 'max:155', 'regex:/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D', $this->notShared($request, $app, $site, 'android_package')],
            'android_sha256' => ['array', 'max:10'],
            'android_sha256.*' => ['string', 'regex:/^[0-9A-F]{2}(?::[0-9A-F]{2}){31}$/D'],
            'supported_tabs' => ['array'],
            'supported_tabs.*' => ['string', 'distinct', Rule::in(SiteMobileApp::TABS)],
            'push_enabled' => ['boolean'],
            'allow_shared' => ['boolean'],
        ];
        foreach (self::KEYS as $field => [, $kind, $environment]) {
            $rules[$field] = ['nullable', 'string', $this->fittingKey($kind, $environment, $teamId)];
        }

        $data = Validator::make($input, $rules, ['regex' => __('ops.invalid_format')], (array) __('site_app.fields'))->validateWithBag('site_app');
        unset($data['allow_shared']);
        foreach (self::KEYS as $field => [$column]) {
            if (array_key_exists($field, $data)) {
                $data[$column] = $data[$field];
                unset($data[$field]);
            }
        }

        return $data;
    }

    /** The same app on two sites lets both send to its users: only on purpose (a test site). */
    private function notShared(Request $request, SiteMobileApp $app, Site $site, string $column): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($request, $app, $site, $column): void {
            // Saving another field of a record that already shares its app asks nothing again.
            if ($request->boolean('allow_shared') || $app->{$column} === $value) {
                return;
            }
            $other = SiteMobileApp::query()->with('site')->where($column, $value)->where('site_id', '!=', $site->id)->first();
            if ($other !== null) {
                $fail(__('site_app.errors.shared', ['site' => $other->site->name ?? $other->site_id]));
            }
        };
    }

    /** @return list<string> slugs of the other sites that can notify the same app */
    private static function sitesWithTheSameApp(SiteMobileApp $app): array
    {
        return SiteMobileApp::query()->with('site')->where('site_id', '!=', $app->site_id)
            ->where(function (Builder $query) use ($app): void {
                $query->whereRaw('1 = 0');
                foreach (array_filter(['ios_bundle_id' => $app->ios_bundle_id, 'android_package' => $app->android_package]) as $column => $value) {
                    $query->orWhere($column, $value);
                }
            })
            ->get()->map(fn (SiteMobileApp $other): string => (string) ($other->site->slug ?? $other->site_id))->values()->all();
    }

    private function fittingKey(string $kind, ?string $environment, ?string $teamId): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($kind, $environment, $teamId): void {
            $key = PushCredential::query()->where('kind', $kind)->find($value);
            if ($key === null || ($environment !== null && ! $key->serves($environment))) {
                $fail(__('site_app.errors.wrong_key'));

                return;
            }
            $apns = $kind === PushCredential::KIND_APNS ? $key->apnsKey() : null;
            if ($apns !== null && $teamId !== null && $apns->teamId !== $teamId) {
                $fail(__('site_app.errors.other_team'));
            }
        };
    }

    /** @return list<string> one fingerprint each, written like keytool does (AA:BB:…) */
    private static function fingerprints(mixed $value): array
    {
        $lines = is_array($value) ? array_filter($value, is_string(...)) : (preg_split('/[\s,;]+/', (string) $value) ?: []);
        $out = [];
        foreach ($lines as $line) {
            $line = strtoupper(trim($line));
            if ($line === '') {
                continue;
            }
            $hex = str_replace(':', '', $line);
            $out[] = preg_match('/^[0-9A-F]{64}$/D', $hex) === 1 ? implode(':', str_split($hex, 2)) : $line;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, Site $site, string $action, ?array $before, array $after): void
    {
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }

    private function back(Site $site): RedirectResponse
    {
        return redirect()->to(route('ops.sites.show', $site).'#infrastructure');
    }
}
