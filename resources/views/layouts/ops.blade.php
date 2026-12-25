<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $opsAppearance }}" @if (auth()->check()) data-theme-source="user" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', __('fleet.title')) — {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <script>
        (function () {
            try {
                var root = document.documentElement;
                if (root.dataset.themeSource === 'user') {
                    return;
                }
                var theme = window.localStorage.getItem('plane-theme');
                if (theme === 'light' || theme === 'semidark' || theme === 'dark') {
                    root.dataset.theme = theme;
                }
            } catch (error) {
                /* Keep the server/default theme when storage is unavailable. */
            }
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/ops.css') }}?v={{ filemtime(public_path('css/ops.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/ops-ui.css') }}?v={{ filemtime(public_path('css/ops-ui.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/plane-refresh.css') }}?v={{ filemtime(public_path('css/plane-refresh.css')) }}">
</head>
<body class="ops-app">
    @php
        $opsUser = auth()->user();
        $role = $opsUser?->opsRole();
        $initial = $opsUser?->initials() ?? '?';
        $avatarUrl = $opsUser?->avatarUrl();
        $currentAppearance = $opsAppearance;
        $currentLocale = app()->getLocale();
        $appearanceOrder = ['light', 'semidark', 'dark'];
        $localeOptions = config('ops.locales', ['en', 'tr']);
        $appearanceIndex = array_search($currentAppearance, $appearanceOrder, true);
        $nextAppearance = $appearanceOrder[(($appearanceIndex === false ? 2 : $appearanceIndex) + 1) % count($appearanceOrder)];
        $localeIndex = array_search($currentLocale, $localeOptions, true);
        $nextLocale = $localeOptions[(($localeIndex === false ? 0 : $localeIndex) + 1) % count($localeOptions)];
        $appearanceChoices = [];
        foreach ($appearanceOrder as $themeValue) {
            $appearanceChoices[] = [
                'value' => $themeValue,
                'label' => __('account.appearance_modes.'.$themeValue),
            ];
        }
        $localeChoices = [];
        foreach ($localeOptions as $localeOption) {
            $localeChoices[] = [
                'value' => $localeOption,
                'label' => __('ops.locale.'.$localeOption),
            ];
        }
    @endphp
    <div class="ops-shell">
        <aside class="ops-sidebar" aria-label="{{ __('ops.nav.primary') }}">
            <a class="ops-brand" href="{{ route('ops.fleet') }}">
                <span class="ops-mark" aria-hidden="true"></span>
                <span class="ops-brand-text">
                    <strong>{{ __('ops.brand') }}</strong>
                    <span>{{ __('ops.brand_sub') }}</span>
                </span>
            </a>

            <nav class="ops-nav">
                <a class="ops-nav-item {{ request()->routeIs('ops.fleet') ? 'is-active' : '' }}" href="{{ route('ops.fleet') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 3.5h5v4h-5v-4Zm6 0h5v6h-5v-6Zm-6 5h5v4h-5v-4Zm6 7v-5h5v5h-5Z" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.fleet') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.activity*') ? 'is-active' : '' }}" href="{{ route('ops.activity') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 3.2v4.6l2.6 1.6M8 14A6 6 0 1 0 8 2a6 6 0 0 0 0 12Z" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.activity') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.rollouts*') ? 'is-active' : '' }}" href="{{ route('ops.rollouts') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 12.5h3v-3h3v-3h3v-3h2M10.5 3.5h3v3" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    {{ __('ops.nav.rollouts') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.sites*') ? 'is-active' : '' }}" href="{{ route('ops.sites') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 13.5V5.2L8 2.5l5.5 2.7v8.3H2.5Zm3-0.5v-4h5v4" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.sites') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.site-packages*', 'ops.site-addons*', 'ops.site-package-requests*') ? 'is-active' : '' }}" href="{{ route('ops.site-packages.index') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 5.5 8 2.75l5.5 2.75L8 8.25 2.5 5.5Zm0 2.75L8 11l5.5-2.75M2.5 11 8 13.75 13.5 11" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.site_packages') }}
                    @include('ops.site-packages._waiting-count')
                </a>
                @if (auth()->user()?->canRunDangerousOps())
                    <a class="ops-nav-item {{ request()->routeIs('ops.site-orders*') ? 'is-active' : '' }}" href="{{ route('ops.site-orders.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 3h1.75l1.5 7h6.5l1.5-5H4.4M6 13.25h.01M11 13.25h.01" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.site_orders') }}
                    </a>
                @endif
                <a class="ops-nav-item {{ request()->routeIs('ops.automation-market.*') ? 'is-active' : '' }}" href="{{ route('ops.automation-market.index') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8.75 2 4 9h3.25L6.75 14 12 6.75H8.5L8.75 2Z" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                    {{ __('ops.nav.automation_market') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.domains*') ? 'is-active' : '' }}" href="{{ route('ops.domains') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="5.25" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="M2.75 8h10.5M8 2.75c1.6 1.7 2.4 3.4 2.4 5.25S9.6 11.55 8 13.25M8 2.75C6.4 4.45 5.6 6.15 5.6 8s.8 3.55 2.4 5.25" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.domains') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.coolify*') ? 'is-active' : '' }}" href="{{ route('ops.coolify.index') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 11.2c-1.2 0-2.2-1-2.2-2.2 0-1 .7-1.9 1.6-2.1A3.2 3.2 0 0 1 8.2 5c.2 0 .3 0 .5.1A2.8 2.8 0 0 1 14 7.8c0 .2 0 .3-.1.5 1 .3 1.6 1.2 1.6 2.2 0 1.3-1 2.4-2.3 2.4H3Z" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.coolify') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.databases*') ? 'is-active' : '' }}" href="{{ route('ops.databases.index') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><ellipse cx="8" cy="4" rx="5" ry="1.75" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="M3 4v8c0 .97 2.24 1.75 5 1.75s5-.78 5-1.75V4M3 8c0 .97 2.24 1.75 5 1.75S13 8.97 13 8" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.databases') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.cloudflare*') ? 'is-active' : '' }}" href="{{ route('ops.cloudflare.index') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.2 11.5h8.1c1.2 0 2.2-1 2.2-2.2 0-1.1-.8-2-1.9-2.2.1-.3.2-.6.2-.9A2.7 2.7 0 0 0 10.1 3.5c-1.1 0-2.1.7-2.5 1.7A3.1 3.1 0 0 0 2.2 8.4c0 1.7 1.4 3.1 3.1 3.1Z" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                    {{ __('ops.nav.cloudflare') }}
                </a>
                <div class="ops-nav-group" role="group" aria-labelledby="ops-nav-mail-label">
                    <span class="ops-nav-group-label" id="ops-nav-mail-label">{{ __('ops.nav.mail') }}</span>
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.mail-customers*') ? 'is-active' : '' }}" href="{{ route('ops.mail-customers.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 13c.4-2.3 2-3.5 4-3.5s3.6 1.2 4 3.5M6.5 7.5a2.2 2.2 0 1 0 0-4.4 2.2 2.2 0 0 0 0 4.4ZM10.5 3.3a2.2 2.2 0 0 1 0 4M12 9.8c.9.6 1.4 1.7 1.6 3.2" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.mail_customers') }}
                    </a>
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.mail-servers*') ? 'is-active' : '' }}" href="{{ route('ops.mail-servers.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 4.5h11v7h-11v-7Zm0 0 5.5 4 5.5-4" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.mail_servers') }}
                    </a>
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.mail-packages*') ? 'is-active' : '' }}" href="{{ route('ops.mail-packages.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 5 8 2.5 13.5 5v6L8 13.5 2.5 11V5Zm0 0L8 7.5 13.5 5M8 7.5v6" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.mail_packages') }}
                    </a>
                    @if ($role === \App\Enums\OpsRole::SuperAdmin)
                        <a class="ops-nav-item is-sub {{ request()->routeIs('ops.comail.mailboxes*') ? 'is-active' : '' }}" href="{{ route('ops.comail.mailboxes') }}">
                            <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.25" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="m10.2 10.2 3.3 3.3" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                            {{ __('ops.nav.comail_mailboxes') }}
                        </a>
                    @endif
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.billing.orders*') ? 'is-active' : '' }}" href="{{ route('ops.billing.orders.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 2.5h9v11l-1.5-1-1.5 1-1.5-1-1.5 1-1.5-1-1.5 1v-11Zm2.5 3h4m-4 2.5h4m-4 2.5h2.5" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" stroke-linecap="round"/></svg>
                        {{ __('billing.nav.orders') }}
                    </a>
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.billing.settings*') ? 'is-active' : '' }}" href="{{ route('ops.billing.settings.edit') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="2" y="4" width="12" height="8.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="M2 7h12M4.5 10.25h2.5" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                        {{ __('billing.nav.settings') }}
                    </a>
                    <a class="ops-nav-item is-sub {{ request()->routeIs('ops.platform-mail*') ? 'is-active' : '' }}" href="{{ route('ops.platform-mail.edit') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M13.5 2.5 2.5 7l4.3 1.7L8.5 13l5-10.5Zm0 0L6.8 8.7" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.platform_mail') }}
                    </a>
                </div>
                <a class="ops-nav-item {{ request()->routeIs('ops.deskron*') ? 'is-active' : '' }}" href="{{ route('ops.deskron.edit') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 7.5a5 5 0 0 1 10 0v2.5a1.5 1.5 0 0 1-1.5 1.5H11V8h2M3 8h2v3.5H4.5A1.5 1.5 0 0 1 3 10V7.5Zm8 4v.5a1.5 1.5 0 0 1-1.5 1.5H8" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    {{ __('ops.nav.deskron') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.trusted-ips*') ? 'is-active' : '' }}" href="{{ route('ops.trusted-ips.edit') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 2 3 4v3.5c0 3 2.1 5.4 5 6.5 2.9-1.1 5-3.5 5-6.5V4L8 2Zm-2 6 1.5 1.5L10.5 6.5" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    {{ __('ops.nav.trusted_ips') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.instagram*') ? 'is-active' : '' }}" href="{{ route('ops.instagram.edit') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="2.5" y="2.5" width="11" height="11" rx="3.25" fill="none" stroke="currentColor" stroke-width="1.25"/><circle cx="8" cy="8" r="2.6" fill="none" stroke="currentColor" stroke-width="1.25"/><circle cx="11.2" cy="4.8" r=".7" fill="currentColor"/></svg>
                    {{ __('ops.nav.instagram') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.search-console*') ? 'is-active' : '' }}" href="{{ route('ops.search-console.edit') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.25" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="m10.2 10.2 3.3 3.3M5.4 8.2V7M7 8.2V5.4M8.6 8.2V6.2" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.search_console') }}
                </a>
                @if (in_array($role, [\App\Enums\OpsRole::SuperAdmin, \App\Enums\OpsRole::Operator], true))
                    <a class="ops-nav-item {{ request()->routeIs('ops.seo-pro*') ? 'is-active' : '' }}" href="{{ route('ops.seo-pro.edit') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.75 12.75h10.5M4 10.5l3-3.25 2.25 2L13 4.5M10.25 4.5H13v2.75" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.seo_pro') }}
                    </a>
                @endif
                <a class="ops-nav-item {{ request()->routeIs('ops.push-gateway*') ? 'is-active' : '' }}" href="{{ route('ops.push-gateway.edit') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 11V7.25a4 4 0 0 1 8 0V11l1 1.25H3L4 11Zm2.75 1.5a1.25 1.25 0 0 0 2.5 0" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.push_gateway') }}
                </a>
                @if (in_array($role, [\App\Enums\OpsRole::SuperAdmin, \App\Enums\OpsRole::Operator], true))
                    <a class="ops-nav-item {{ request()->routeIs('ops.deamon-mcp*') ? 'is-active' : '' }}" href="{{ route('ops.deamon-mcp.index') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M6 3.5v3M10 3.5v3M4.5 6.5h7v2a3.5 3.5 0 0 1-7 0v-2ZM8 12v2" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('ops.nav.deamon_mcp') }}
                    </a>
                @endif
                <a class="ops-nav-item {{ request()->routeIs('ops.themes*') ? 'is-active' : '' }}" href="{{ route('ops.themes') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3.5h10v9H3v-9Zm2 3h6M5 9h4" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.themes') }}
                </a>
                <a class="ops-nav-item {{ request()->routeIs('ops.settings*') ? 'is-active' : '' }}" href="{{ route('ops.settings') }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="2.25" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="M8 2.5v1.5M8 12v1.5M2.5 8h1.5M12 8h1.5M4.1 4.1l1.1 1.1M10.8 10.8l1.1 1.1M11.9 4.1l-1.1 1.1M5.2 10.8l-1.1 1.1" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg>
                    {{ __('ops.nav.settings') }}
                </a>
            </nav>

            <div class="ops-sidebar-foot">
                <details class="ops-user-menu" data-user-menu>
                    <summary class="ops-user-trigger" aria-label="{{ __('ops.user_menu.open') }}">
                        @if ($avatarUrl)
                            <img class="ops-user-avatar" src="{{ $avatarUrl }}" alt="">
                        @else
                            <span class="ops-user-avatar" aria-hidden="true">{{ $initial }}</span>
                        @endif
                        <span class="ops-user-copy">
                            <strong>{{ $opsUser?->name }}</strong>
                            <span>{{ $role?->label() ?? __('ops.user_menu.no_role') }}</span>
                        </span>
                        <svg class="ops-user-chevron" viewBox="0 0 16 16" aria-hidden="true"><path d="m4 6 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </summary>
                    <div class="ops-user-popover">
                        <div class="ops-user-popover-head">
                            <strong>{{ $opsUser?->name }}</strong>
                            <span>{{ $opsUser?->email }}</span>
                            <span>{{ $role?->label() ?? __('ops.user_menu.no_role') }}</span>
                        </div>

                        <a class="ops-menu-link {{ request()->routeIs('ops.account.show') ? 'is-active' : '' }}" href="{{ route('ops.account.show') }}">{{ __('ops.user_menu.account') }}</a>


                        <div class="ops-menu-section">
                            <span class="ops-menu-label">{{ __('ops.user_menu.preferences') }}</span>
                            <div class="ops-pref-stack">
                                <form method="POST" action="{{ route('ops.account.appearance') }}" data-pref-form="appearance">
                                    @csrf
                                    <input type="hidden" name="appearance" value="{{ $nextAppearance }}" data-pref-next>
                                    <button
                                        class="ops-pref-cycle"
                                        type="submit"
                                        data-pref="appearance"
                                        data-current="{{ $currentAppearance }}"
                                        data-options='@json($appearanceChoices)'
                                        data-aria-template="{{ __('ops.user_menu.cycle_appearance', ['mode' => ':mode']) }}"
                                        aria-label="{{ __('ops.user_menu.cycle_appearance', ['mode' => __('account.appearance_modes.'.$currentAppearance)]) }}"
                                    >
                                        <svg data-icon="light" viewBox="0 0 16 16" aria-hidden="true" @if ($currentAppearance !== 'light') hidden @endif>
                                            <circle cx="8" cy="8" r="3.1" fill="none" stroke="currentColor" stroke-width="1.35"/>
                                            <path d="M8 1.6v1.5M8 12.9v1.5M1.6 8h1.5M12.9 8h1.5M3.3 3.3l1.1 1.1M11.6 11.6l1.1 1.1M12.7 3.3l-1.1 1.1M4.4 11.6l-1.1 1.1" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/>
                                        </svg>
                                        <svg data-icon="semidark" viewBox="0 0 16 16" aria-hidden="true" @if ($currentAppearance !== 'semidark') hidden @endif>
                                            <circle cx="8" cy="8" r="5.2" fill="none" stroke="currentColor" stroke-width="1.35"/>
                                            <path d="M8 2.8v10.4A5.2 5.2 0 0 0 8 2.8Z" fill="currentColor"/>
                                        </svg>
                                        <svg data-icon="dark" viewBox="0 0 16 16" aria-hidden="true" @if ($currentAppearance !== 'dark') hidden @endif>
                                            <path d="M10.6 2.7A5.4 5.4 0 1 0 13.4 10 4.4 4.4 0 0 1 10.6 2.7Z" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linejoin="round"/>
                                        </svg>
                                        <span class="ops-pref-cycle-copy">
                                            <strong data-pref-label>{{ __('account.appearance_modes.'.$currentAppearance) }}</strong>
                                            <span>{{ __('ops.user_menu.appearance') }}</span>
                                        </span>
                                    </button>
                                </form>

                                <form method="POST" action="{{ route('ops.account.locale') }}" data-pref-form="locale">
                                    @csrf
                                    <input type="hidden" name="locale" value="{{ $nextLocale }}" data-pref-next>
                                    <button
                                        class="ops-pref-cycle"
                                        type="submit"
                                        data-pref="locale"
                                        data-current="{{ $currentLocale }}"
                                        data-options='@json($localeChoices)'
                                        data-aria-template="{{ __('ops.user_menu.cycle_language', ['locale' => ':locale']) }}"
                                        aria-label="{{ __('ops.user_menu.cycle_language', ['locale' => __('ops.locale.'.$currentLocale)]) }}"
                                    >
                                        <svg viewBox="0 0 16 16" aria-hidden="true">
                                            <circle cx="8" cy="8" r="5.2" fill="none" stroke="currentColor" stroke-width="1.35"/>
                                            <path d="M2.8 8h10.4M8 2.8c1.6 1.7 2.4 3.5 2.4 5.2S9.6 11.5 8 13.2C6.4 11.5 5.6 9.7 5.6 8S6.4 4.5 8 2.8Z" fill="none" stroke="currentColor" stroke-width="1.25"/>
                                        </svg>
                                        <span class="ops-pref-cycle-copy">
                                            <strong data-pref-label>{{ __('ops.locale.'.$currentLocale) }}</strong>
                                            <span>{{ __('ops.user_menu.language') }}</span>
                                        </span>
                                    </button>
                                </form>
                            </div>
                        </div>

                        <div class="ops-menu-section">
                            <form method="POST" action="{{ url('/logout') }}" data-ops-native>
                                @csrf
                                <button type="submit" class="ops-menu-button">{{ __('ops.user_menu.sign_out') }}</button>
                            </form>
                        </div>
                    </div>
                </details>
            </div>
        </aside>

        <div class="ops-main">
            <header class="ops-topbar">
                <div class="ops-topbar-start">
                    @hasSection('breadcrumbs')
                        <nav class="ops-breadcrumbs" aria-label="{{ __('ops.breadcrumbs') }}">@yield('breadcrumbs')</nav>
                    @endif
                    <h1 class="ops-page-title">@yield('title', __('fleet.title'))</h1>
                </div>
                <div class="ops-topbar-meta">
                    @hasSection('actions')
                        <div class="ops-topbar-actions">@yield('actions')</div>
                    @endif
                    <button type="button" class="ops-icon-btn ops-shortcuts-trigger" data-ops-shortcuts-open aria-label="{{ __('ops.shortcuts.open') }}" title="{{ __('ops.shortcuts.title') }}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="1.5" y="4" width="13" height="8" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.25"/><path d="M4.2 6.6h.01M6.6 6.6h.01M9 6.6h.01M11.4 6.6h.01M5 9.4h6" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
                    </button>
                </div>
            </header>
            <div class="ops-content @yield('content_class')">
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
            </div>
        </div>
    </div>
    @include('ops.partials.confirm-modal')
    @include('ops.partials.jobs-widget')
    @include('ops.partials.shortcuts-overlay')
    @include('ops.partials.palette')
    <script src="{{ asset('js/ops-contracts.js') }}?v={{ filemtime(public_path('js/ops-contracts.js')) }}" defer></script>
    <script src="{{ asset('js/ops-confirm.js') }}?v={{ filemtime(public_path('js/ops-confirm.js')) }}" defer></script>
    <script src="{{ asset('js/ops-ui.js') }}?v={{ filemtime(public_path('js/ops-ui.js')) }}" defer></script>
    <script src="{{ asset('js/ops-jobs.js') }}?v={{ filemtime(public_path('js/ops-jobs.js')) }}" defer></script>
    <script src="{{ asset('js/ops-async.js') }}?v={{ filemtime(public_path('js/ops-async.js')) }}" defer></script>
    <script src="{{ asset('js/ops-list.js') }}?v={{ filemtime(public_path('js/ops-list.js')) }}" defer></script>
    <script src="{{ asset('js/ops-app-health.js') }}?v={{ filemtime(public_path('js/ops-app-health.js')) }}" defer></script>
    <script src="{{ asset('js/ops-shortcuts.js') }}?v={{ filemtime(public_path('js/ops-shortcuts.js')) }}" defer></script>
    <script src="{{ asset('js/ops-palette.js') }}?v={{ filemtime(public_path('js/ops-palette.js')) }}" defer></script>
    @yield('scripts')
</body>
</html>
