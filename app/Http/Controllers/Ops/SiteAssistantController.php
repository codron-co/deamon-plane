<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\SiteAssistant\AssistantState;
use App\Services\SiteAssistant\AssistantSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Site assistant (docs/modules/site-assistant.md): one site on or off, and the stop for all. Super Admin only. */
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
        AuditLog::query()->create([
            'actor_user_id' => $request->user()?->id,
            'action' => $stopped ? 'site_assistant.stopped' : 'site_assistant.resumed',
            'subject_type' => SiteAssistantSetting::class,
            'subject_id' => '1',
            'before' => ['stopped' => $before],
            'after' => ['stopped' => $stopped, 'sites' => $sites],
            'ip' => $request->ip(),
        ]);

        return redirect()->to(route('ops.settings').'#site-assistant-heading')
            ->with('status', trans_choice('site_assistant.flash.'.($stopped ? 'stopped' : 'resumed'), $sites, ['count' => $sites]));
    }
}
