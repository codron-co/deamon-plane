{{-- Also drawn for unknown addresses, where no session or user is loaded: nothing here reads the database. --}}
@extends('layouts.guest')

@section('title', __('errors.not_found.title'))

@section('content')
    <section class="guest-card" aria-labelledby="not-found-heading">
        <div class="guest-brand">
            <h1 id="not-found-heading">{{ __('errors.not_found.title') }}</h1>
        </div>
        <p class="guest-lede">{{ __('errors.not_found.lede') }}</p>
        {{-- Payment pages belong to customers, who have no panel. --}}
        @unless (request()->is('pay', 'pay/*'))
            <a class="btn btn-primary btn-block" href="{{ url('/') }}">{{ __('errors.not_found.home') }}</a>
        @endunless
    </section>
@endsection
