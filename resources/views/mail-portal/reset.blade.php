@extends('mail-portal.layout')

@section('title', 'Yeni şifre · E-posta yönetimi')

@section('form')
    <h1 class="mp-title">Yeni şifre belirleyin</h1>
    <p class="mp-sub">{{ $email }} ile giriş için kullanacağınız şifre. Açık oturumlarınız kapanır.</p>
    <form class="mp-form" method="post">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @endif
        @include('mail-portal._new-password')
        <button class="mp-btn mp-btn--main" type="submit">Şifreyi kaydet</button>
        @csrf
    </form>
@endsection
