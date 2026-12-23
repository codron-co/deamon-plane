@extends('mail-portal.layout')

@section('title', 'Şifremi unuttum · E-posta yönetimi')

@section('form')
    <h1 class="mp-title">Şifremi unuttum</h1>
    <p class="mp-sub">Giriş yaptığınız e-posta adresini yazın, size şifre yenileme bağlantısı gönderelim.</p>
    <form class="mp-form" method="post" action="/sifremi-unuttum">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @endif
        <div class="mp-field">
            <label for="email">E-posta</label>
            <input class="mp-input" id="email" name="email" type="email" value="{{ $email }}" autocomplete="username" maxlength="190" required autofocus>
        </div>
        <button class="mp-btn mp-btn--main" type="submit">Bağlantı gönder</button>
        @csrf
    </form>
    <p class="mp-links"><a class="mp-link" href="/giris">Girişe dön</a></p>
@endsection
