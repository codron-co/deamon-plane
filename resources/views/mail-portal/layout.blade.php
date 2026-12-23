{{--
    Customer pages of the mail portal (posta.codron.co).

    Sections: title (required), head, and one of
      content  the whole page (panel.blade.php)
      form     a simple centred page: sign-in, invitation, set password. The classes to use inside
               are listed at the top of public/css/mail-panel.css.
--}}
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#ffffff">
    <meta name="format-detection" content="telephone=no, email=no, address=no">
    <title>@yield('title')</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/mail-panel.css') }}?v={{ filemtime(public_path('css/mail-panel.css')) }}">
    @yield('head')
</head>
<body class="mail-portal">
@hasSection('form')
    <main class="mail-panel mp-auth"><div class="mp-auth-in">@yield('form')</div></main>
@else
    @yield('content')
@endif
@stack('scripts')
</body>
</html>
