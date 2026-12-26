<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\SiteAssistant\AssistantState;
use App\Services\SiteAssistant\AssistantSwitch;
use App\Services\SiteAssistant\Worker\AssistantModels;
use App\Services\SiteAssistant\Worker\AssistantPause;
use App\Services\SiteAssistant\Worker\ModelClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Site assistant (docs/modules/site-assistant.md): one site on or off, the stop for all, and the worker. Super Admin only. */
class SiteAssistantController extends Controller
{
    public function update(Request $request, Site $site, AssistantSwitch $switch): RedirectResponse
    {
        $this->authorize('ops.danger');
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $back = redirect()->to(route('ops.sites.show', $site).'#modules');

        // Closing always works; opening only where the site can take it.
        $now = AssistantSwitch::state($site);
        if ($enabled && $now->impossible()) {
            return $back->with('error', __('site_assistant.hints.'.$now->value));
        }

        $state = $switch->set($site, $enabled);
        $site->auditLogs()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $enabled ? 'site.assistant.enabled' : 'site.assistant.disabled',
            'before' => ['state' => $now->value],
            'after' => ['state' => $state->value, 'error' => $site->assistant_push_error],
            'ip' => $request->ip(),
        ]);

        return $state === AssistantState::Failed
            // A warning, not an error: the choice is saved, so the page has to show the new state.
            ? $back->with('warning', __('site_assistant.flash.failed'))
            : $back->with('status', __('site_assistant.flash.'.($enabled ? 'enabled' : 'disabled'), ['name' => $site->name]));
    }

    public function stop(Request $request, AssistantSwitch $switch): RedirectResponse
    {
        $this->authorize('ops.danger');
        $stopped = (bool) $request->validate(['stopped' => ['required', 'boolean']])['stopped'];
        $before = SiteAssistantSetting::stopped();
        $sites = $switch->stopAll($stopped);
        $this->audit($request, $stopped ? 'site_assistant.stopped' : 'site_assistant.resumed', ['stopped' => $before], ['stopped' => $stopped, 'sites' => $sites]);

        return self::settingsPage()
            ->with('status', trans_choice('site_assistant.flash.'.($stopped ? 'stopped' : 'resumed'), $sites, ['count' => $sites]));
    }

    /** The worker that calls the model. Without a key on the server it cannot be switched on. */
    public function worker(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        if ($enabled && ! ModelClient::hasKey()) {
            return self::settingsPage()->with('error', __('site_assistant.worker.no_key_hint'));
        }

        $settings = SiteAssistantSetting::current();
        $before = $settings->worker_enabled;
        $settings->worker_enabled = $enabled;
        $settings->save();
        // Switched on by hand: whatever made it rest was looked at.
        AssistantPause::lift();
        $this->audit($request, $enabled ? 'site_assistant.worker_enabled' : 'site_assistant.worker_disabled', ['worker_enabled' => $before], ['worker_enabled' => $enabled]);

        return self::settingsPage()->with('status', __('site_assistant.flash.'.($enabled ? 'worker_on' : 'worker_off')));
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->authorize('ops.danger');
        // Below the first call every request would go straight to the team; to stop, there is the switch.
        $model = $request->input('model');
        $model = is_string($model) && AssistantModels::knows($model) ? $model : AssistantModels::DEFAULT;
        $min = SiteAssistantSetting::minCapUsd($model);
        $tooLow = __('site_assistant.worker.errors.min', ['model' => AssistantModels::names()[$model], 'min' => number_format($min, 2, app()->getLocale() === 'tr' ? ',' : '.', '')]);
        $data = $request->validate([
            'model' => ['required', 'string', Rule::in(array_keys(AssistantModels::names()))],
            'monthly_cap_usd' => ['required', 'numeric', 'decimal:0,2', 'min:'.$min, 'max:'.SiteAssistantSetting::MAX_MONTHLY_CAP_USD],
            'site_cap_usd' => ['required', 'numeric', 'decimal:0,2', 'min:'.$min, 'lte:monthly_cap_usd'],
            'request_cap_usd' => ['required', 'numeric', 'decimal:0,2', 'min:'.$min, 'lte:site_cap_usd'],
        ], [
            'monthly_cap_usd.min' => $tooLow,
            'site_cap_usd.min' => $tooLow,
            'request_cap_usd.min' => $tooLow,
            'monthly_cap_usd.max' => __('site_assistant.worker.errors.monthly', ['max' => SiteAssistantSetting::MAX_MONTHLY_CAP_USD]),
            'site_cap_usd.lte' => __('site_assistant.worker.errors.site'),
            'request_cap_usd.lte' => __('site_assistant.worker.errors.request'),
        ], (array) __('site_assistant.worker.fields'));

        $settings = SiteAssistantSetting::current();
        $shown = static fn (): array => ['model' => $settings->modelId(), ...$settings->only(['monthly_cap_usd', 'site_cap_usd', 'request_cap_usd'])];
        $before = $shown();
        $settings->fill([
            'model' => $data['model'] === AssistantModels::DEFAULT ? null : $data['model'],
            'monthly_cap_usd' => (float) $data['monthly_cap_usd'],
            'site_cap_usd' => (float) $data['site_cap_usd'],
            'request_cap_usd' => (float) $data['request_cap_usd'],
        ])->save();
        $this->audit($request, 'site_assistant.settings_updated', $before, $shown());

        return self::settingsPage()->with('status', __('site_assistant.flash.settings'));
    }

    private static function settingsPage(): RedirectResponse
    {
        return redirect()->to(route('ops.settings').'#site-assistant-heading');
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $action, array $before, array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $action,
            'subject_type' => SiteAssistantSetting::class,
            'subject_id' => '1',
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
        ]);
    }
}
