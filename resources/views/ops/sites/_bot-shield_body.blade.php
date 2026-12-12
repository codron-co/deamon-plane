@php
    /** @var \App\Models\Site $site */
    /** @var \App\Services\BotShield\BotShieldResult $result */
    $shield = $result->state;
    $effective = $shield['effective_mode'] ?? null;
    $selected = $shield['plane_mode'] ?? 'auto';
    $tone = match ($effective) {
        'enforce' => 'ok',
        'observe' => 'deploying',
        default => 'unknown',
    };
    $fmt = static fn (int $value): string => number_format($value, 0, ',', '.');
@endphp
{{-- Fetched into #site-bot-shield by ops-lazy-panels.js and swapped by sites-bot-shield.js. No <script>: injected HTML does not run it. --}}
<div class="site-card-head">
    <h3 id="site-bot-shield-heading">
        {{ __('bot_shield.title') }} <small class="muted">{{ __('bot_shield.scope') }}</small>
        @include('ops.dashboard._hint', ['text' => __('bot_shield.lede')])
        @if ($effective !== null)
            <span class="status-chip status-{{ $tone }}" data-bot-shield-effective="{{ $effective }}">{{ __('bot_shield.modes.'.$effective) }}</span>
        @endif
    </h3>
    <button type="button" class="ops-icon-btn" data-lazy-retry aria-label="{{ __('bot_shield.refresh') }}" title="{{ __('bot_shield.refresh') }}">
        <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.5">
            <path d="M13.2 8A5.2 5.2 0 1 1 11.6 4.2" stroke-linecap="round"/>
            <path d="M13.2 3.2v3h-3" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </button>
</div>

@if ($shield === null)
    <p class="site-note" role="status" data-bot-shield-error="{{ $result->error }}">{{ $result->message() }}</p>
@else
    <div
        class="site-operation-line site-bot-shield-line"
        data-bot-shield
        data-url="{{ route('ops.sites.bot-shield.update', $site) }}"
        data-working-label="{{ __('bot_shield.working') }}"
        data-error-label="{{ __('bot_shield.errors.request_failed') }}"
        data-confirm-title="{{ __('bot_shield.confirm.title') }}"
        data-confirm-label="{{ __('bot_shield.confirm.label') }}"
    >
        <div class="field">
            <span class="field-label">{{ __($effective === 'observe' ? 'bot_shield.facts.would_stop' : 'bot_shield.facts.stopped') }}</span>
            <strong data-bot-shield-count>{{ $fmt($effective === 'observe' ? $shield['would_stop_24h'] : $shield['stopped_24h']) }}</strong>
        </div>
        <div class="field">
            <label class="field-label" for="bot_shield_mode">{{ __('bot_shield.facts.mode') }}</label>
            <select id="bot_shield_mode" class="field-input" data-bot-shield-mode data-current="{{ $selected }}" @disabled(! $canEdit)>
                @foreach (['auto', 'off', 'observe', 'enforce'] as $option)
                    <option value="{{ $option }}" data-confirm="{{ __('bot_shield.confirm.'.$option, ['name' => $site->name]) }}" @selected($selected === $option)>{{ __('bot_shield.modes.'.$option) }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <p class="field-hint" role="status" data-bot-shield-status hidden></p>
    <p class="ops-alert" role="alert" data-bot-shield-failed hidden></p>
    @if ($shield['level'] === 'high')
        <p class="site-note">{{ __('bot_shield.level_high') }}</p>
    @endif
    @if ($shield['apply_error'] !== null)
        <p class="ops-alert ops-alert-warning" role="status">{{ __('bot_shield.apply_error', ['error' => $shield['apply_error']]) }}</p>
    @endif
@endif
