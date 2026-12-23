@extends('layouts.ops')

@section('title', __('mail_customers.new'))

@section('breadcrumbs')
    <a href="{{ route('ops.mail-customers.index') }}">{{ __('mail_customers.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('mail_customers.create.short') }}</span>
@endsection

@php
    $boxes = array_values((array) old('mailboxes', []));
    $boxes = $boxes === [] ? [['local_part' => '', 'quota_mb' => null]] : $boxes;
    $storage = fn (int $mb): string => \App\Services\MailCustomers\MailCustomerList::gigabytes($mb * 1048576).' GB';
@endphp

@section('content')
    {{-- Native submit: errors belong next to the fields, and the answer page shows links once. --}}
    <form method="POST" action="{{ route('ops.mail-customers.store') }}" class="ops-form mc-form" data-ops-native data-ops-pending data-mail-customer-form novalidate>
        @csrf
        @if ($errors->any())
            <p class="ops-alert" role="alert">{{ __('mail_customers.create.check') }}</p>
        @endif

        <section class="site-card">
            <div class="field">
                <label class="field-label" for="mc-name">{{ __('mail_customers.create.name') }}</label>
                <input id="mc-name" class="field-input" name="name" value="{{ old('name') }}" maxlength="255" required autocomplete="off" @error('name') aria-invalid="true" aria-describedby="mc-name-error" @enderror>
                @error('name') <p class="field-error" id="mc-name-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="mc-domain">{{ __('mail_customers.create.domain') }}</label>
                <p class="field-hint" id="mc-domain-hint">{{ __('mail_customers.create.domain_hint') }}</p>
                <input id="mc-domain" class="field-input" name="domain" value="{{ old('domain') }}" maxlength="253" required inputmode="url" autocapitalize="none" autocomplete="off" spellcheck="false" data-mail-domain aria-describedby="mc-domain-hint @error('domain') mc-domain-error @enderror" @error('domain') aria-invalid="true" @enderror>
                @error('domain') <p class="field-error" id="mc-domain-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="mc-package">{{ __('mail_customers.create.package') }}</label>
                <select id="mc-package" class="field-input" name="mail_package_id" required @error('mail_package_id') aria-invalid="true" aria-describedby="mc-package-error" @enderror>
                    <option value="">{{ __('mail_customers.create.package_pick') }}</option>
                    @foreach ($packages as $package)
                        <option value="{{ $package->id }}" @selected((string) old('mail_package_id') === (string) $package->id)>{{ __($package->price_monthly === null ? 'mail_customers.create.package_option' : 'mail_customers.create.package_price', ['name' => $package->name, 'boxes' => $package->mailbox_limit, 'storage' => $storage($package->storage_mb), 'price' => \App\Services\SitePackages\Money::short($package->price_monthly, $package->currency)]) }}</option>
                    @endforeach
                </select>
                @error('mail_package_id') <p class="field-error" id="mc-package-error" role="alert">{{ $message }}</p> @enderror
            </div>
        </section>

        <fieldset class="site-card mc-boxes" data-mail-boxes>
            <legend class="field-label">{{ __('mail_customers.create.boxes') }}</legend>
            <p class="field-hint">{{ __('mail_customers.create.boxes_hint') }}</p>
            @error('mailboxes') <p class="field-error" role="alert">{{ $message }}</p> @enderror
            <div class="mc-box-rows" data-mail-box-rows>
                @foreach ($boxes as $index => $box)
                    @include('ops.mail-customers._box-row', ['index' => $index, 'box' => is_array($box) ? $box : []])
                @endforeach
            </div>
            <template data-mail-box-template>@include('ops.mail-customers._box-row', ['index' => '__INDEX__', 'box' => []])</template>
            <button type="button" class="btn btn-ghost btn-sm" data-mail-box-add hidden>
                <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                {{ __('mail_customers.create.add_box') }}
            </button>
        </fieldset>

        <section class="site-card">
            <div class="field">
                <label class="field-label" for="mc-manager-email">{{ __('mail_customers.create.manager_email') }}</label>
                <p class="field-hint" id="mc-manager-hint">{{ __('mail_customers.create.manager_hint') }}</p>
                <input id="mc-manager-email" class="field-input" type="email" name="manager_email" value="{{ old('manager_email') }}" maxlength="190" placeholder="{{ __('mail_customers.create.manager_placeholder') }}" autocomplete="off" aria-describedby="mc-manager-hint @error('manager_email') mc-manager-error @enderror" @error('manager_email') aria-invalid="true" @enderror>
                @error('manager_email') <p class="field-error" id="mc-manager-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label class="field-label" for="mc-manager-name">{{ __('mail_customers.create.manager_name') }}</label>
                <input id="mc-manager-name" class="field-input" name="manager_name" value="{{ old('manager_name') }}" maxlength="160" autocomplete="off">
                @error('manager_name') <p class="field-error" role="alert">{{ $message }}</p> @enderror
            </div>
        </section>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary" data-pending-label="{{ __('mail_customers.create.pending') }}">{{ __('mail_customers.create.submit') }}</button>
        </div>
    </form>
@endsection

@section('scripts')
    <script src="{{ asset('js/mail-customers.js') }}?v={{ filemtime(public_path('js/mail-customers.js')) }}" defer></script>
@endsection
