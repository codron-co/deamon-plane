@php
    // Served under https://mcp.codron.co/deamon too, where the host root is not Plane:
    // assets always come from Plane's own URL.
    $planeAssets = rtrim(\App\Support\PublicAppUrl::forAgents(), '/');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="light" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') — Deamon</title>
    <link rel="icon" href="{{ $planeAssets }}/favicon.svg" type="image/svg+xml">
    @include('layouts.partials.ops-styles', ['opsAssetBase' => $planeAssets])
</head>
<body class="ops-guest">
    <main class="guest-shell">
        @yield('content')
    </main>
</body>
</html>
