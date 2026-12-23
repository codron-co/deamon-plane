{{-- Invitation: a new person chooses a password, a known one ($known) proves the existing one, which is the mailbox's for $mailbox. --}}
@extends('mail-portal.layout')

@section('title', 'Davet · E-posta yönetimi')

@section('form')
    <h1 class="mp-title">{{ $customer }}</h1>
    <p class="mp-sub">Bu müşterinin e-posta hesaplarını yönetmeye davet edildiniz. {{ $email }} adresiyle gireceksiniz.</p>
    <form class="mp-form" method="post">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @endif
        @if ($known)
            <input type="text" name="username" value="{{ $email }}" autocomplete="username" readonly hidden>
            <div class="mp-field">
                <label for="password">{{ $mailbox ? 'E-posta şifreniz' : 'Mevcut şifreniz' }}</label>
                <input class="mp-input" id="password" name="password" type="password" autocomplete="current-password" required autofocus aria-describedby="password-hint">
                <p class="mp-hint" id="password-hint">{{ $mailbox ? 'Bu kutunun e-posta şifresini yazın; yönetim ekranına hep onunla girersiniz.' : 'Bu adresle zaten bir hesabınız var; aynı şifreyle devam edersiniz.' }}</p>
            </div>
            <button class="mp-btn mp-btn--main" type="submit">Daveti kabul et</button>
        @else
            @include('mail-portal._new-password')
            <button class="mp-btn mp-btn--main" type="submit">Şifreyi kaydet ve gir</button>
        @endif
        @csrf
    </form>
    @if ($known)
        <p class="mp-links"><a class="mp-link" href="/sifremi-unuttum">Şifremi unuttum</a></p>
    @endif
@endsection
