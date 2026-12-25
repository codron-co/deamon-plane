@extends('layouts.ops')

@section('title', __('site_orders.create.title'))

@section('breadcrumbs')
    <a href="{{ route('ops.site-orders.index') }}">{{ __('site_orders.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('site_orders.create.title') }}</span>
@endsection

@php
    use App\Models\SiteAgreement;
    use App\Services\SitePackages\Money;

    $price = static fn ($package): string => $package->price_monthly === null ? __('site_packages.no_price') : Money::short($package->price_monthly, $package->currency).' '.__('site_packages.card.per_month');
@endphp

@section('content')
    <form method="POST" action="{{ route('ops.site-orders.store') }}" class="ops-form mc-form" data-ops-native data-ops-pending>
        @csrf
        @unless ($settings->enabled)
            <p class="ops-alert ops-alert-warning">{{ __('site_orders.create.off') }} <a href="{{ route('ops.site-orders.settings') }}">{{ __('site_orders.settings.title') }}</a></p>
        @endunless
        @if ($errors->any())
            <p class="ops-alert" role="alert">{{ __('site_orders.create.check') }}</p>
        @endif

        <section class="site-card">
            <p class="field-hint">{{ __('site_orders.create.hint') }}</p>
            <div class="field">
                <label class="field-label" for="so-site-name">{{ __('site_orders.fields.site_name') }}</label>
                <input id="so-site-name" class="field-input" name="site_name" value="{{ old('site_name') }}" maxlength="160" required autocomplete="off" @error('site_name') aria-invalid="true" aria-describedby="so-site-name-error" @enderror>
                @error('site_name') <p class="field-error" id="so-site-name-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="so-subdomain">{{ __('site_orders.fields.subdomain') }}</label>
                <div class="site-order-address">
                    <input id="so-subdomain" class="field-input" name="subdomain" value="{{ old('subdomain') }}" maxlength="34" pattern="[a-z0-9]+(-[a-z0-9]+)*" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="so-subdomain-hint @error('subdomain') so-subdomain-error @enderror" @error('subdomain') aria-invalid="true" @enderror>
                    <span>.{{ $settings->domain() }}</span>
                </div>
                <p class="field-hint" id="so-subdomain-hint">{{ __('site_orders.create.subdomain_hint') }}</p>
                @error('subdomain') <p class="field-error" id="so-subdomain-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="so-package">{{ __('site_orders.columns.package') }}</label>
                <select id="so-package" class="field-input" name="site_package_id" required @error('site_package_id') aria-invalid="true" aria-describedby="so-package-error" @enderror>
                    <option value="">{{ __('site_orders.create.pick') }}</option>
                    @foreach ($packages as $package)
                        <option value="{{ $package->id }}" @selected(old('site_package_id') === $package->id)>{{ $package->name }} ({{ $price($package) }})</option>
                    @endforeach
                </select>
                @error('site_package_id') <p class="field-error" id="so-package-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="so-period">{{ __('site_orders.fields.period') }}</label>
                <select id="so-period" class="field-input" name="period">
                    @foreach (SiteAgreement::PERIODS as $period)
                        <option value="{{ $period }}" @selected(old('period') === $period)>{{ __('site_packages.periods.'.$period) }}</option>
                    @endforeach
                </select>
            </div>
        </section>

        <section class="site-card">
            @foreach (['customer_name' => ['text', 160, true], 'customer_email' => ['email', 190, true], 'customer_phone' => ['tel', 40, false]] as $field => [$type, $max, $required])
                <div class="field">
                    <label class="field-label" for="so-{{ $field }}">{{ __('site_orders.fields.'.$field) }}</label>
                    <input id="so-{{ $field }}" class="field-input" type="{{ $type }}" name="{{ $field }}" value="{{ old($field) }}" maxlength="{{ $max }}" @required($required) autocomplete="off" @error($field) aria-invalid="true" aria-describedby="so-{{ $field }}-error" @enderror>
                    @if ($field === 'customer_email')
                        <p class="field-hint">{{ __('site_orders.create.email_hint') }}</p>
                    @endif
                    @error($field) <p class="field-error" id="so-{{ $field }}-error" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </section>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary" data-pending-label="{{ __('ops.actions.working') }}" @disabled(! $settings->enabled)>{{ __('site_orders.create.submit') }}</button>
        </div>
    </form>
@endsection
