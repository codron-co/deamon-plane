@extends('layouts.guest')

@section('title', __('platform_mail.unsubscribe.title'))

@section('content')
    <section class="guest-card" aria-labelledby="unsubscribe-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32">
            <div>
                <h1 id="unsubscribe-heading">{{ __('platform_mail.unsubscribe.title') }}</h1>
            </div>
        </div>
        <p class="guest-lede">{{ __('platform_mail.unsubscribe.done') }}</p>
    </section>
@endsection
