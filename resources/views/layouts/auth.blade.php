{{-- Sign in: the CMS admin/auth/layout. The form column with the brand on top, and the brand
     panel beside it on wide screens. Styles come from css/deamon/auth.css. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', __('auth.title')) — {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @include('layouts.partials.theme-boot')
    @include('layouts.partials.ops-styles')
    <link rel="stylesheet" href="{{ asset('css/deamon/auth.css') }}?v={{ filemtime(public_path('css/deamon/auth.css')) }}">
</head>
<body class="auth-body">
    <div class="auth-layout">
        <main class="auth-layout__main">
            <a class="auth-brand" href="{{ route('login') }}">
                <span class="auth-brand__tile" aria-hidden="true">
                    <img class="auth-brand__mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32">
                </span>
                <span>Plane</span>
            </a>
            <div class="auth-layout__center">
                <div class="auth-form">
                    @yield('content')
                </div>
            </div>
        </main>
        <div class="auth-aside" aria-hidden="true">
            <div class="auth-aside__glow"></div>
            <div class="auth-aside__grid"></div>
            <div class="auth-aside__content">
                <img class="auth-aside__logo" src="{{ asset('brand/deamon/logo-white.png') }}" alt="" width="233" height="59">
            </div>
        </div>
    </div>
    <script src="{{ asset('js/password-toggle.js') }}?v={{ filemtime(public_path('js/password-toggle.js')) }}" defer></script>
</body>
</html>
