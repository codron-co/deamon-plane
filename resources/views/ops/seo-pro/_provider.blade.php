@php
    $slug = $account->slug;
    $state = $account->state();
    $id = 'seo-pro-'.$slug;
    $isDataForSeo = $slug === \App\Models\SeoProProvider::DATAFORSEO;
@endphp
<details class="site-technical-card push-details" data-seo-provider="{{ $slug }}">
    <summary>
        <span>
            <strong>{{ __('seo_pro.providers.'.$slug.'.name') }}</strong>
            <small>{{ __('seo_pro.providers.'.$slug.'.use') }}</small>
        </span>
        <span class="seo-pro-summary-end">
            <span class="status-chip {{ ['ready' => 'status-active', 'broken' => 'status-error'][$state] ?? '' }}">{{ __('seo_pro.state.'.$state) }}</span>
            <span class="site-disclosure-icon" aria-hidden="true"></span>
        </span>
    </summary>

    <div class="push-form seo-pro-form">
        @if ($account->last_error)
            <p class="ops-alert" role="alert">
                {{ __('seo_pro.last_error', ['time' => $account->last_error_at?->format('d.m.Y H:i')]) }}
                {{ \App\Http\Controllers\Ops\SeoProSettingsController::errorText($account->last_error) }}
            </p>
        @elseif ($account->checked_at)
            <p class="field-hint">{{ __('seo_pro.checked', ['time' => $account->checked_at->format('d.m.Y H:i')]) }}</p>
        @endif
        @if ($slug === 'gemini')
            <p class="ops-alert ops-alert-warning">{{ __('seo_pro.gemini_terms') }} <a href="https://aistudio.google.com/docs/terms" target="_blank" rel="noopener noreferrer">{{ __('seo_pro.gemini_terms_link') }}</a></p>
        @endif

        <form id="{{ $id }}-form" method="POST" action="{{ route('ops.seo-pro.provider', $slug) }}" class="ops-form" data-ops-pending data-reload-on-success>
            @csrf
            @method('PUT')
            <div class="field">
                <input type="hidden" name="enabled" value="0">
                <label class="field-check"><input type="checkbox" name="enabled" value="1" @checked($account->enabled) @disabled(! $canEdit)> <span>{{ __('seo_pro.fields.enabled') }}</span></label>
            </div>
            @if ($isDataForSeo)
                <div class="field">
                    <label class="field-label" for="{{ $id }}-login">{{ __('seo_pro.fields.login') }}</label>
                    <input id="{{ $id }}-login" class="field-input" type="text" name="login" value="" autocomplete="off" spellcheck="false" @disabled(! $canEdit)>
                    <p class="field-hint">{{ $account->hasSecret() ? __('seo_pro.saved_value') : __('seo_pro.login_hint') }}</p>
                </div>
            @endif
            <div class="field">
                <label class="field-label" for="{{ $id }}-secret">{{ __('seo_pro.fields.'.($isDataForSeo ? 'password' : 'secret')) }}</label>
                <input id="{{ $id }}-secret" class="field-input" type="password" name="secret" value="" autocomplete="new-password" @disabled(! $canEdit)>
                <p class="field-hint">
                    {{ $account->hasSecret() ? __('seo_pro.saved_value') : __('seo_pro.secret_hint') }}
                    <a href="{{ __('seo_pro.providers.'.$slug.'.url') }}" target="_blank" rel="noopener noreferrer">{{ __('seo_pro.key_page') }}</a>
                </p>
            </div>
            @if ($account->isEngine())
                <div class="field">
                    <label class="field-label" for="{{ $id }}-model">{{ __('seo_pro.fields.model') }}</label>
                    <input id="{{ $id }}-model" class="field-input" type="text" name="model" value="{{ $account->modelName() }}" maxlength="80" autocomplete="off" spellcheck="false" @disabled(! $canEdit)>
                    <p class="field-hint">{{ __('seo_pro.model_hint', ['model' => config('seo_pro.engines.'.$slug.'.model'), 'cost' => number_format((float) config('seo_pro.unknown_model_estimate'), 2, ',', '.')]) }}</p>
                </div>
            @endif
        </form>

        @if ($canEdit)
            <div class="form-actions">
                <button type="submit" form="{{ $id }}-form" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save') }}</button>
                @if ($account->hasSecret())
                    <form method="POST" action="{{ route('ops.seo-pro.test', $slug) }}" data-ops-pending data-reload-on-success>
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('seo_pro.test') }}</button>
                    </form>
                @endif
            </div>
        @else
            <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
        @endif
    </div>
</details>
