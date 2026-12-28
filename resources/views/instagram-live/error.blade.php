@extends('layouts.guest')

@section('title', __('instagram_live.public.error_title'))

@section('content')
    <section class="guest-card" aria-labelledby="instagram-live-error-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32">
            <h1 id="instagram-live-error-heading">{{ __('instagram_live.public.error_title') }}</h1>
        </div>
        <p class="guest-lede">{{ __('instagram_live.public.error_lede') }}</p>
    </section>
@endsection
