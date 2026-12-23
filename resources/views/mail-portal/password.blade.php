{{-- The user of a mailbox sets its password through a one-time link (PasswordLinkController). --}}
@extends('mail-portal.layout')

@section('title', 'Şifre belirleyin')

@section('form')
    <h1 class="mp-title">Şifrenizi belirleyin</h1>
    <p class="mp-sub">{{ $address }} hesabının yeni şifresini yazın.</p>
    <form class="mp-form" method="post">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @endif
        {{-- So a password manager stores the password under this address. --}}
        <input type="text" name="username" value="{{ $address }}" autocomplete="username" readonly hidden>
        <div class="mp-field">
            <label for="password">Yeni şifre</label>
            <input class="mp-input" id="password" name="password" type="password" autocomplete="new-password" minlength="6" maxlength="128" required autofocus aria-describedby="password-hint">
            <p class="mp-hint" id="password-hint">En az 6 karakter. Başka yerde kullanmadığınız uzun bir şifre seçin.</p>
        </div>
        <div class="mp-field">
            <label for="password_confirmation">Yeni şifre (tekrar)</label>
            <input class="mp-input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="6" maxlength="128" required>
        </div>
        <button class="mp-btn mp-btn--main" type="submit">Şifreyi kaydet</button>
    </form>
@endsection
