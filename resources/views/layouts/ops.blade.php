<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#ffffff">
    @include('layouts.partials.theme-boot', ['themeSidebar' => true, 'themeSaved' => auth()->check() ? \App\Enums\Appearance::from($opsAppearance)->theme() : null])
    <title>@yield('title', __('fleet.title')) — {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    {{-- First paint waits for the whole page, so the sidebar never shows up half drawn between two pages. --}}
    <link rel="expect" href="#admin-content" blocking="render">
    @include('layouts.partials.ops-styles')
</head>
<body class="ops-app">
    @php
        $opsUser = auth()->user();
        $opsSections = \App\Support\OpsNavigation::sections(request());
    @endphp
    <div class="shell-root ops-shell" data-slot="sidebar-wrapper" data-admin-shell="cms">
        <a class="shell-skip-link" href="#admin-content">{{ __('ops.nav.skip') }}</a>

        @include('layouts.partials.sidebar')

        <div class="shell-inset ops-main" data-slot="sidebar-inset">
            @include('layouts.partials.header')
            <main id="admin-content" class="admin-content ops-content @yield('content_class')" tabindex="-1">
                <div class="ui-page-header ops-page-header">
                    <div class="ui-page-header-copy">
                        @hasSection('breadcrumbs')
                            <nav class="ops-breadcrumbs" aria-label="{{ __('ops.breadcrumbs') }}">@yield('breadcrumbs')</nav>
                        @endif
                        <h1 class="ui-page-title ops-page-title">@yield('title', __('fleet.title'))</h1>
                    </div>
                    @hasSection('actions')
                        <div class="ui-page-actions ops-page-actions">@yield('actions')</div>
                    @endif
                </div>
                @if (session('status'))
                    <p class="ops-flash" role="status">{{ session('status') }}</p>
                @endif
                @if (session('warning'))
                    <p class="ops-alert ops-alert-warning" role="status">{{ session('warning') }}</p>
                @endif
                @if (session('error'))
                    <p class="ops-alert" role="alert">{{ session('error') }}</p>
                @endif
                @yield('content')
            </main>
        </div>
    </div>
    @include('ops.partials.confirm-modal')
    @include('ops.partials.jobs-widget')
    @include('ops.partials.shortcuts-overlay')
    @include('ops.partials.palette')
    <script src="{{ asset('js/deamon/ui-shell.js') }}?v={{ filemtime(public_path('js/deamon/ui-shell.js')) }}" defer></script>
    <script src="{{ asset('js/ops-contracts.js') }}?v={{ filemtime(public_path('js/ops-contracts.js')) }}" defer></script>
    <script src="{{ asset('js/ops-confirm.js') }}?v={{ filemtime(public_path('js/ops-confirm.js')) }}" defer></script>
    <script src="{{ asset('js/ops-ui.js') }}?v={{ filemtime(public_path('js/ops-ui.js')) }}" defer></script>
    <script src="{{ asset('js/ops-jobs.js') }}?v={{ filemtime(public_path('js/ops-jobs.js')) }}" defer></script>
    <script src="{{ asset('js/ops-async.js') }}?v={{ filemtime(public_path('js/ops-async.js')) }}" defer></script>
    <script src="{{ asset('js/ops-list.js') }}?v={{ filemtime(public_path('js/ops-list.js')) }}" defer></script>
    <script src="{{ asset('js/ops-app-health.js') }}?v={{ filemtime(public_path('js/ops-app-health.js')) }}" defer></script>
    <script src="{{ asset('js/ops-shortcuts.js') }}?v={{ filemtime(public_path('js/ops-shortcuts.js')) }}" defer></script>
    <script src="{{ asset('js/ops-palette.js') }}?v={{ filemtime(public_path('js/ops-palette.js')) }}" defer></script>
    <script src="{{ asset('js/ops-mobile.js') }}?v={{ filemtime(public_path('js/ops-mobile.js')) }}" defer></script>
    @yield('scripts')
</body>
</html>
