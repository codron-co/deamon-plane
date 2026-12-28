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
</head>
<body class="ops-guest">
    <main class="guest-shell @yield('shell_class')">
        @yield('content')
    </main>
</body>
</html>
