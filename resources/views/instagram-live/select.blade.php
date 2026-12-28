@extends('layouts.guest')

@section('title', __('instagram_live.public.select_title'))

@section('content')
    <section class="guest-card" aria-labelledby="instagram-live-select-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32">
            <h1 id="instagram-live-select-heading">{{ __('instagram_live.public.select_title') }}</h1>
        </div>
        <p class="guest-lede">{{ __('instagram_live.public.select_lede', ['site' => $site->name]) }}</p>
        <form method="POST" action="{{ route('instagram-live.store') }}" class="ig-live-form">
            @csrf
            <div class="ig-live-accounts" role="radiogroup" aria-labelledby="instagram-live-select-heading">
                @foreach ($accounts as $account)
                    <label class="ig-live-account">
                        <input type="radio" name="account" value="{{ $account['id'] }}" required @checked(count($accounts) === 1)>
                        <span>
                            <strong>{{ $account['username'] !== '' ? '@'.$account['username'] : $account['id'] }}</strong>
                            @if ($account['page'] !== '')<small>{{ __('instagram_live.public.page', ['page' => $account['page']]) }}</small>@endif
                        </span>
                    </label>
                @endforeach
            </div>
            @error('account')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <div class="ig-live-actions">
                <a class="btn btn-ghost" href="{{ $cancelUrl }}">{{ __('instagram_live.public.cancel') }}</a>
                <button type="submit" class="btn btn-primary">{{ __('instagram_live.public.connect') }}</button>
            </div>
        </form>
    </section>
@endsection
