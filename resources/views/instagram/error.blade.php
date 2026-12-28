@extends('layouts.guest')

@section('title', __('instagram.public.error_title'))

@section('content')
    <section class="guest-card" aria-labelledby="instagram-error-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32">
            <div>
                <h1 id="instagram-error-heading">{{ __('instagram.public.error_title') }}</h1>
            </div>
        </div>
        <p class="guest-lede">{{ $reason === 'not_configured' ? __('instagram.public.error_not_configured') : __('instagram.public.error_lede') }}</p>
    </section>
@endsection
