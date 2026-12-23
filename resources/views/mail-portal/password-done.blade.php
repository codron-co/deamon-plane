@extends('mail-portal.layout')

@section('title', 'Şifreniz kaydedildi')

@section('form')
    <h1 class="mp-title">Şifreniz kaydedildi</h1>
    <p class="mp-sub">{{ $address }} hesabına artık yeni şifrenizle girersiniz. Telefonunuzda ve bilgisayarınızda bu hesap kuruluysa şifreyi orada da güncelleyin.</p>
    @if ($webmailUrl)
        <div class="mp-form"><a class="mp-btn mp-btn--main" href="{{ $webmailUrl }}" rel="noreferrer">E-postamı aç</a></div>
    @endif
@endsection
