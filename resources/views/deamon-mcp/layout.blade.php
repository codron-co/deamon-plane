@php
    // Served under https://mcp.codron.co/deamon too, where the host root is not Plane:
    // assets always come from Plane's own URL.
    $planeAssets = rtrim(\App\Support\PublicAppUrl::forAgents(), '/');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') — Deamon</title>
    <link rel="icon" href="{{ $planeAssets }}/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ $planeAssets }}/css/ops.css">
    <link rel="stylesheet" href="{{ $planeAssets }}/css/ops-ui.css">
</head>
<body class="ops-guest">
    <main class="guest-shell">
        @yield('content')
    </main>
</body>
</html>
