@extends('mail-portal.layout')

@section('title', 'Giriş · E-posta yönetimi')

@section('form')
    <h1 class="mp-title">E-posta yönetimi</h1>
    <p class="mp-sub">Kurumsal e-posta hesaplarınızı yönetmek için giriş yapın.</p>
    <form class="mp-form" method="post" action="/giris">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @elseif ($status)
            <div class="mp-banner mp-banner--info" role="status"><p>{{ $status }}</p></div>
        @endif
        <div class="mp-field">
            <label for="email">E-posta</label>
            <input class="mp-input" id="email" name="email" type="email" value="{{ $email }}" autocomplete="username" maxlength="190" required @if ($email === '') autofocus @endif>
        </div>
        <div class="mp-field">
            <label for="password">Şifre</label>
            <input class="mp-input" id="password" name="password" type="password" autocomplete="current-password" aria-describedby="password-hint" required @if ($email !== '') autofocus @endif>
            <p class="mp-hint" id="password-hint">Kurumsal e-posta adresinizle giriyorsanız e-posta şifrenizi yazın.</p>
        </div>
        <button class="mp-btn mp-btn--main" type="submit">Giriş yap</button>
        @csrf
    </form>
    <p class="mp-links"><a class="mp-link" href="/sifremi-unuttum">Şifremi unuttum</a></p>
@endsection
