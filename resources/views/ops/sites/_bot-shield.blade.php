@php
    /** @var \App\Models\Site $site */
@endphp
<article id="site-bot-shield" class="site-card site-operation" aria-labelledby="site-bot-shield-heading">
    {{-- Read from the CMS on first view of this tab (ops-lazy-panels.js), so the detail page never waits on the site agent. --}}
    <div data-lazy-panel data-lazy-url="{{ route('ops.sites.bot-shield.panel', $site) }}" aria-live="polite" aria-busy="true">
        <div class="site-card-head">
            <h3 id="site-bot-shield-heading">{{ __('bot_shield.title') }} <small class="muted">{{ __('bot_shield.scope') }}</small></h3>
        </div>
        <p class="site-note" data-lazy-loading>{{ __('bot_shield.loading') }}</p>
        <p class="ops-alert" role="alert" data-lazy-error hidden>
            {{ __('bot_shield.load_failed') }}
            <button type="button" class="btn btn-secondary btn-sm" data-lazy-retry>{{ __('bot_shield.retry') }}</button>
        </p>
    </div>
</article>
