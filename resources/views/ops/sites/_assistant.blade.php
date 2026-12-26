@php
    /** @var \App\Models\Site $site */
    $assistant = \App\Services\SiteAssistant\AssistantSwitch::state($site);
    $assistantOn = (bool) $site->assistant_enabled;
@endphp
{{-- One line: the site assistant (docs/modules/site-assistant.md). Super Admin only. --}}
<article class="site-card site-assistant" data-site-assistant="{{ $assistant->value }}">
    <div class="site-modules-text">
        <span class="site-modules-name">
            <span id="site-assistant-name">{{ __('site_assistant.title') }}</span>
            @include('ops.dashboard._hint', ['text' => __('site_assistant.lede')])
            <span class="status-chip status-{{ $assistant->tone() }}">{{ $assistant->label() }}</span>
        </span>
        <span class="site-modules-tagline" id="site-assistant-hint">{{ __('site_assistant.hints.'.$assistant->value) }}</span>
    </div>
    <form
        method="POST"
        action="{{ route('ops.sites.assistant.update', $site) }}"
        data-ops-pending
        data-reload-on-success
        @unless ($assistantOn)
            data-confirm="{{ __('site_assistant.confirm.enable') }}"
            data-confirm-title="{{ __('site_assistant.toggle', ['name' => $site->name]) }}"
            data-confirm-label="{{ __('site_assistant.confirm.enable_label') }}"
        @endunless
    >
        @csrf
        @method('PUT')
        <input type="hidden" name="enabled" value="{{ $assistantOn ? '0' : '1' }}">
        <button
            type="submit"
            class="site-switch"
            role="switch"
            aria-checked="{{ $assistantOn ? 'true' : 'false' }}"
            aria-label="{{ __('site_assistant.toggle', ['name' => $site->name]) }}"
            aria-describedby="site-assistant-hint"
            title="{{ __('site_assistant.toggle', ['name' => $site->name]) }}"
            @disabled(! $assistantOn && $assistant->impossible())
        ><span class="site-switch-thumb" aria-hidden="true"></span></button>
    </form>
</article>
