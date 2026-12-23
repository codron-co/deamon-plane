@php
    /** @var \App\Models\Site $site */
    $app = \App\Models\SiteMobileApp::forSite($site);
    $canEditApp = auth()->user()?->can('ops.danger') ?? false;
    $appState = $app->pushState();
    $appErrors = $errors->getBag('site_app');
    $pushKeys = $canEditApp ? \App\Models\PushCredential::query()->orderBy('label')->get() : collect();
    $appCounts = $app->exists ? \App\Models\PushDailyCount::summary((string) $site->id) : ['statuses' => [], 'reasons' => []];
    $appSent = $appCounts['statuses']['sent'] ?? 0;
@endphp

<article id="site-mobile-app" class="site-card site-operation" aria-labelledby="site-mobile-app-heading">
    <div class="site-card-head">
        <h3 id="site-mobile-app-heading">
            {{ __('site_app.title') }} @include('ops.dashboard._hint', ['text' => __('site_app.lede')])
        </h3>
        @if ($canEditApp && $app->exists)
            <form method="POST" action="{{ route('ops.sites.app.push', $site) }}" data-ops-pending data-reload-on-success>@csrf<button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_app.actions.push') }}</button></form>
        @endif
    </div>

    @if (! $app->exists)
        <p class="site-note">{{ __('site_app.empty') }}</p>
    @else
        <dl class="site-fact-list is-compact">
            <div><dt>{{ __('site_app.facts.ios') }}</dt><dd>{{ $app->ios_bundle_id ?? __('ops.none') }}</dd></div>
            <div><dt>{{ __('site_app.facts.android') }}</dt><dd>{{ $app->android_package ?? __('ops.none') }}</dd></div>
            <div><dt>{{ __('site_app.facts.push') }}</dt><dd data-site-app-push="{{ $app->push_enabled ? 'on' : 'off' }}">{{ __('site_app.push.'.($app->push_enabled ? 'on' : 'off')) }}@if ($appCounts['statuses'] !== []) · {{ __('push_gateway.summary.counts', ['sent' => number_format($appSent, 0, ',', '.'), 'not_sent' => number_format(array_sum($appCounts['statuses']) - $appSent, 0, ',', '.')]) }}@endif</dd></div>
            <div><dt>{{ __('site_app.facts.site') }}</dt><dd><span class="status-chip status-{{ ['ok' => 'ok', 'failed' => 'error'][$appState] ?? 'unknown' }}" data-site-app-state="{{ $appState }}">{{ __('site_app.states.'.$appState) }}</span></dd></div>
        </dl>
        @if ($appState === 'failed')
            <p class="ops-alert ops-alert-warning" role="status" data-site-app-error="{{ $app->configure_error }}">{{ \App\Services\SiteApps\SiteAppConfigurer::errorText($app->configure_error) }}</p>
        @endif
        @include('ops.push-gateway._reasons', ['reasons' => $appCounts['reasons']])
    @endif

    @if ($appErrors->any())
        <div class="ops-alert" role="alert">
            @foreach ($appErrors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if ($canEditApp)
        <details class="site-technical-card" @if ($appErrors->any()) open @endif>
            <summary><span><strong>{{ __('site_app.actions.'.($app->exists ? 'edit' : 'add')) }}</strong></span><span class="site-disclosure-icon" aria-hidden="true"></span></summary>
            <form method="POST" action="{{ route('ops.sites.app.update', $site) }}" class="ops-form push-form" data-ops-pending data-reload-on-success>
                @csrf
                @method('PUT')
                @foreach (['ios_bundle_id' => 155, 'apple_team_id' => 10, 'android_package' => 155] as $field => $max)
                    <div class="field">
                        <label class="field-label" for="site_app_{{ $field }}">{{ __('site_app.fields.'.$field) }}</label>
                        <input id="site_app_{{ $field }}" class="field-input" type="text" name="{{ $field }}" value="{{ old($field, $app->{$field}) }}" maxlength="{{ $max }}" autocomplete="off" spellcheck="false">
                    </div>
                @endforeach
                <div class="field">
                    <label class="field-label" for="site_app_android_sha256">{{ __('site_app.fields.android_sha256') }}</label>
                    <textarea id="site_app_android_sha256" class="field-input field-textarea" name="android_sha256" rows="3" autocomplete="off" spellcheck="false">{{ is_string(old('android_sha256')) ? old('android_sha256') : implode("\n", $app->android_sha256 ?? []) }}</textarea>
                    <p class="field-hint">{{ __('site_app.hints.android_sha256') }}</p>
                </div>
                <fieldset class="field">
                    <legend class="field-label">{{ __('site_app.fields.supported_tabs') }}</legend>
                    <input type="hidden" name="supported_tabs[]" value="">
                    <div class="push-tabs">
                    @foreach (\App\Models\SiteMobileApp::TABS as $tab)
                        <label class="field-check">
                            <input type="checkbox" name="supported_tabs[]" value="{{ $tab }}" @checked(in_array($tab, (array) old('supported_tabs', $app->supported_tabs ?? []), true))>
                            <span>{{ __('site_app.tabs.'.$tab) }}</span>
                        </label>
                    @endforeach
                    </div>
                </fieldset>
                @foreach (['apns_production_key' => ['apns', 'production', 'apns_production_credential_id'], 'apns_sandbox_key' => ['apns', 'sandbox', 'apns_sandbox_credential_id'], 'fcm_key' => ['fcm', null, 'fcm_credential_id']] as $field => [$kind, $environment, $column])
                    <div class="field">
                        <label class="field-label" for="site_app_{{ $field }}">{{ __('site_app.fields.'.$field) }}</label>
                        <select id="site_app_{{ $field }}" class="field-input" name="{{ $field }}">
                            <option value="">{{ __('site_app.no_key') }}</option>
                            @foreach ($pushKeys->where('kind', $kind)->filter(fn ($key) => $environment === null || $key->serves($environment)) as $key)
                                <option value="{{ $key->id }}" @selected(old($field, $app->{$column}) === $key->id)>{{ $key->label }} (…{{ $key->last4 }})</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <p class="field-hint"><a href="{{ route('ops.push-gateway.edit') }}">{{ __('site_app.keys_link') }}</a></p>
                <div class="field">
                    <input type="hidden" name="push_enabled" value="0">
                    <label class="field-check">
                        <input type="checkbox" name="push_enabled" value="1" @checked((bool) old('push_enabled', $app->push_enabled))>
                        <span>{{ __('site_app.fields.push_enabled') }}</span>
                    </label>
                    <label class="field-check">
                        <input type="checkbox" name="allow_shared" value="1">
                        <span>{{ __('site_app.fields.allow_shared') }}</span>
                    </label>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_app.actions.save') }}</button>
                </div>
            </form>
        </details>
    @endif
</article>
