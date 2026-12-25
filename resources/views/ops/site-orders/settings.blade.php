@extends('layouts.ops')

@section('title', __('site_orders.settings.title'))

@section('breadcrumbs')
    <a href="{{ route('ops.site-orders.index') }}">{{ __('site_orders.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('site_orders.settings.title') }}</span>
@endsection

@php
    use App\Services\SitePackages\Money;

    $pickedPackages = (array) old('package_ids', $settings->package_ids ?? []);
    $pickedThemes = (array) old('theme_ids', $settings->theme_ids ?? []);
    $prices = static fn ($package): string => implode(', ', array_filter([
        $package->price_monthly === null ? null : Money::short($package->price_monthly, $package->currency).' '.__('site_packages.card.per_month'),
        $package->price_yearly === null ? null : Money::short($package->price_yearly, $package->currency).' '.__('site_packages.card.per_year'),
    ])) ?: __('site_packages.no_price');
@endphp

@section('content')
    <form method="POST" action="{{ route('ops.site-orders.settings.update') }}" class="ops-form mc-form" data-ops-native data-ops-pending>
        @csrf
        @method('PUT')
        @if ($errors->any())
            <div class="ops-alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <section class="site-card">
            <div class="field">
                <input type="hidden" name="enabled" value="0">
                <label class="field-check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->enabled))> <span>{{ __('site_orders.settings.fields.enabled') }}</span></label>
                <p class="field-hint">{{ __('site_orders.settings.enabled_hint') }}</p>
            </div>
            <dl class="site-fact-list site-order-checks">
                @foreach ($checks as $key => $ok)
                    <div data-site-order-check="{{ $key }}" data-ok="{{ $ok ? '1' : '0' }}"><dt>{{ __('site_orders.settings.checks.'.$key) }}</dt><dd><span class="status-chip {{ $ok ? 'status-ok' : 'status-warning' }}">{{ __('site_orders.settings.'.($ok ? 'ready' : 'missing')) }}</span></dd></div>
                @endforeach
            </dl>
        </section>

        <section class="site-card">
            <div class="field">
                <label class="field-label" for="so-webhook-url">{{ __('site_orders.settings.webhook_url') }}</label>
                <input id="so-webhook-url" class="field-input" type="text" value="{{ route('webhooks.site-orders') }}" readonly>
            </div>
            <div class="field">
                <label class="field-label" for="so-secret">{{ __('site_orders.settings.fields.webhook_secret') }}</label>
                <input id="so-secret" class="field-input" type="password" name="webhook_secret" value="" minlength="32" maxlength="255" autocomplete="new-password" aria-describedby="so-secret-hint">
                <p class="field-hint" id="so-secret-hint">{{ $settings->hasSecret() ? __('site_orders.settings.secret_saved') : __('site_orders.settings.secret_hint') }}</p>
            </div>
        </section>

        <section class="site-card">
            <fieldset class="field site-order-picks">
                <legend class="field-label">{{ __('site_orders.settings.fields.package_ids') }}</legend>
                @forelse ($packages as $package)
                    <label class="field-check"><input type="checkbox" name="package_ids[]" value="{{ $package->id }}" @checked(in_array($package->id, $pickedPackages, true))> <span>{{ $package->name }} <span class="muted">{{ $prices($package) }}@if ($package->is_internal), {{ __('site_orders.settings.internal') }}@endif</span></span></label>
                @empty
                    <p class="field-hint">{{ __('site_orders.settings.no_packages') }}</p>
                @endforelse
                <p class="field-hint">{{ __('site_orders.settings.packages_hint') }}</p>
            </fieldset>
            <div class="field">
                <label class="field-label" for="so-vat">{{ __('site_orders.settings.fields.vat_rate') }}</label>
                <input id="so-vat" class="field-input" type="number" name="vat_rate" value="{{ old('vat_rate', $settings->vat_rate) }}" min="0" max="100" step="1" required>
            </div>
        </section>

        <section class="site-card">
            <div class="field">
                <label class="field-label" for="so-theme">{{ __('site_orders.settings.fields.starter_theme_id') }}</label>
                <select id="so-theme" class="field-input" name="starter_theme_id">
                    <option value="">{{ __('site_orders.settings.theme_none') }}</option>
                    @foreach ($themes as $theme)
                        <option value="{{ $theme->theme_id }}" @selected(old('starter_theme_id', $settings->starter_theme_id) === $theme->theme_id)>{{ $theme->name }} ({{ $theme->theme_id }})</option>
                    @endforeach
                </select>
                <p class="field-hint">{{ __('site_orders.settings.theme_hint') }}</p>
            </div>
            @if ($themes->isNotEmpty())
                <details class="package-request-limits" @if ($pickedThemes !== []) open @endif>
                    <summary>{{ __('site_orders.settings.fields.theme_ids') }} ({{ count($pickedThemes) }})</summary>
                    <fieldset class="field site-order-picks is-scroll">
                        <legend class="visually-hidden">{{ __('site_orders.settings.fields.theme_ids') }}</legend>
                        @foreach ($themes as $theme)
                            <label class="field-check"><input type="checkbox" name="theme_ids[]" value="{{ $theme->theme_id }}" @checked(in_array($theme->theme_id, $pickedThemes, true))> <span>{{ $theme->name }} <span class="muted">{{ $theme->theme_id }}</span></span></label>
                        @endforeach
                    </fieldset>
                    <p class="field-hint">{{ __('site_orders.settings.themes_hint') }}</p>
                </details>
            @endif
            <div class="field">
                <label class="field-label" for="so-domain">{{ __('site_orders.settings.fields.base_domain') }}</label>
                <input id="so-domain" class="field-input" name="base_domain" value="{{ old('base_domain', $settings->base_domain) }}" maxlength="190" required autocapitalize="none" autocomplete="off" spellcheck="false">
                <p class="field-hint">{{ __('site_orders.settings.domain_hint') }}</p>
            </div>
            @if ($cloudflare->count() > 1)
                <div class="field">
                    <label class="field-label" for="so-cloudflare">{{ __('site_orders.settings.fields.cloudflare_setting_id') }}</label>
                    <select id="so-cloudflare" class="field-input" name="cloudflare_setting_id">
                        <option value="">{{ __('site_orders.settings.cloudflare_default') }}</option>
                        @foreach ($cloudflare as $account)
                            <option value="{{ $account->id }}" @selected((string) old('cloudflare_setting_id', $settings->cloudflare_setting_id) === (string) $account->id)>{{ $account->name ?: '#'.$account->id }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </section>

        <section class="site-card">
            <div class="field">
                <label class="field-label" for="so-support">{{ __('site_orders.settings.fields.support_email') }}</label>
                <input id="so-support" class="field-input" type="email" name="support_email" value="{{ old('support_email', $settings->support_email) }}" maxlength="190" autocomplete="off">
                <p class="field-hint">{{ __('site_orders.settings.support_hint') }}</p>
            </div>
            <div class="field">
                <label class="field-label" for="so-account">{{ __('site_orders.settings.fields.account_url') }}</label>
                <input id="so-account" class="field-input" type="url" name="account_url" value="{{ old('account_url', $settings->account_url) }}" maxlength="255" placeholder="{{ \App\Services\SiteOrders\SiteOrderMailer::DEFAULT_ACCOUNT_URL }}" autocomplete="off">
                <p class="field-hint">{{ __('site_orders.settings.account_hint') }}</p>
            </div>
        </section>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save') }}</button>
        </div>
    </form>
@endsection
