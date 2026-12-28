@php
    $assistantStopped = \App\Models\SiteAssistantSetting::stopped();
    $assistantSites = \App\Models\Site::query()->where('assistant_enabled', true)->count();
@endphp
{{-- Stop for all sites and the worker (docs/modules/site-assistant.md). Super Admin only. --}}
<section
    class="settings-panel"
    aria-labelledby="site-assistant-heading"
    data-settings-section
    data-settings-haystack="{{ \App\Support\Ops\SettingsJump::haystackFor('site_assistant') }}"
>
    <details class="settings-fold" data-settings-fold="site-assistant-heading" @if ($errors->any()) open @endif>
    <summary><h2 id="site-assistant-heading">{{ __('site_assistant.title') }}</h2><span class="site-disclosure-icon" aria-hidden="true"></span></summary>
    <div class="settings-fold-body">
    <p class="field-hint">{{ __('site_assistant.lede') }}</p>

    <div class="site-assistant-fleet">
        <span class="status-chip {{ $assistantStopped ? 'status-warning' : ($assistantSites > 0 ? 'status-active' : '') }}">{{ __('site_assistant.fleet.'.($assistantStopped ? 'stopped' : 'running')) }}</span>
        <span class="field-hint">{{ trans_choice('site_assistant.fleet.'.($assistantStopped ? 'kept' : 'sites'), $assistantSites, ['count' => $assistantSites]) }}</span>
        <form
            method="POST"
            action="{{ route('ops.site-assistant.stop') }}"
            data-ops-pending
            data-reload-on-success
            data-confirm="{{ __('site_assistant.confirm.'.($assistantStopped ? 'resume' : 'stop')) }}"
            data-confirm-title="{{ __('site_assistant.confirm.'.($assistantStopped ? 'resume' : 'stop').'_title') }}"
            data-confirm-label="{{ __('site_assistant.actions.'.($assistantStopped ? 'resume' : 'stop')) }}"
            data-confirm-danger="{{ $assistantStopped ? 'false' : 'true' }}"
        >
            @csrf
            @method('PUT')
            <input type="hidden" name="stopped" value="{{ $assistantStopped ? '0' : '1' }}">
            <button type="submit" class="btn {{ $assistantStopped ? 'btn-secondary' : 'btn-danger' }}" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_assistant.actions.'.($assistantStopped ? 'resume' : 'stop')) }}</button>
        </form>
    </div>

    @include('ops.settings.partials.site-assistant-worker')
    </div>
    </details>
</section>
