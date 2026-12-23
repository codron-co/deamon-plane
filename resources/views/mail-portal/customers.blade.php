@extends('mail-portal.layout')

@section('title', 'Müşteri seçin · E-posta yönetimi')

@section('form')
    <h1 class="mp-title">Müşteri seçin</h1>
    <p class="mp-sub">Hangi müşterinin e-postalarını yöneteceksiniz?</p>
    <form class="mp-form" method="post" action="/musteri">
        @if ($error)
            <div class="mp-alert" role="alert"><p>{{ $error }}</p></div>
        @endif
        <div class="mp-group">
            @foreach ($accesses as $access)
                <button class="mp-row" type="submit" name="customer" value="{{ $access->site_id }}" @if ($access->site_id === $current) aria-current="true" @endif>
                    <span class="mp-row-main">
                        <span class="mp-row-title">{{ $access->site->name }}</span>
                        <span class="mp-row-hint">{{ $access->site->primary_domain }}</span>
                    </span>
                    @if ($access->site_id === $current)
                        <span class="mp-row-value">Açık</span>
                    @endif
                </button>
            @endforeach
        </div>
        @csrf
    </form>
    <form class="mp-links" method="post" action="/cikis">
        @csrf
        <button class="mp-link" type="submit">Çıkış yap</button>
    </form>
@endsection
