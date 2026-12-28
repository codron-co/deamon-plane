@extends('layouts.auth')

@section('title', __('auth.title'))

@section('content')
    <div class="auth-head">
        <h1 class="auth-title">{{ __('auth.heading') }}</h1>
        <p class="auth-description">{{ __('auth.lede') }}</p>
    </div>

    @if ($errors->any())
        <div class="ops-alert" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('login') }}" class="auth-fields">
        @csrf
        <div class="auth-field">
            <label class="auth-label" for="email">{{ __('auth.email') }}</label>
            <input id="email" class="field-input" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"@if ($errors->any()) aria-invalid="true"@endif>
        </div>
        <div class="auth-field">
            <label class="auth-label" for="password">{{ __('auth.password') }}</label>
            <div class="field-password">
                <input id="password" class="field-input" type="password" name="password" required autocomplete="current-password" data-password-input>
                <button type="button" class="field-password-toggle" data-password-toggle data-label-show="{{ __('auth.show_password') }}" data-label-hide="{{ __('auth.hide_password') }}" aria-label="{{ __('auth.show_password') }}" title="{{ __('auth.show_password') }}" aria-pressed="false" hidden>
                    <x-ops.icon name="eye" size="16" data-password-icon-show />
                    <x-ops.icon name="eye-off" size="16" data-password-icon-hide />
                </button>
            </div>
        </div>
        <label class="auth-check">
            <input type="checkbox" name="remember">
            <span>{{ __('auth.remember') }}</span>
        </label>
        <button type="submit" class="btn btn-primary auth-submit">{{ __('auth.submit') }}</button>
    </form>
@endsection
