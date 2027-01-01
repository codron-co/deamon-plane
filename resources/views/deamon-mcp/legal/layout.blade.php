@php
    $other = $lang === 'en' ? 'tr' : 'en';
    $appQuery = $claude ? '&app=claude' : '';
    $appParams = $claude ? ['app' => 'claude'] : [];
    $labels = $lang === 'en'
        ? ['privacy' => 'Privacy', 'terms' => 'Terms', 'support' => 'Support', 'switch' => 'Türkçe', 'updated' => 'Last updated: 21 December 2026']
        : ['privacy' => 'Gizlilik', 'terms' => 'Koşullar', 'support' => 'Destek', 'switch' => 'English', 'updated' => 'Son güncelleme: 21 Aralık 2026'];
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') — Deamon for {{ $brand }}</title>
    <link rel="alternate" hreflang="{{ $other }}" href="{{ url()->current() }}?lang={{ $other }}{{ $appQuery }}">
    <style>
        :root { --bg: #ffffff; --fg: #1d1d1f; --muted: #6e6e73; --line: #e5e5ea; --accent: #4f46e5; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #111113; --fg: #f5f5f7; --muted: #a1a1a6; --line: #2c2c2e; --accent: #8b85ff; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--fg); font: 16px/1.6 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; -webkit-text-size-adjust: 100%; }
        .wrap { max-width: 720px; margin: 0 auto; padding: 24px 16px 64px; }
        header { display: flex; flex-wrap: wrap; gap: 12px 20px; align-items: center; justify-content: space-between; padding-bottom: 16px; border-bottom: 1px solid var(--line); }
        .brand { font-weight: 600; color: var(--fg); text-decoration: none; }
        nav { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: 15px; }
        nav a { color: var(--muted); text-decoration: none; }
        nav a[aria-current="page"] { color: var(--fg); font-weight: 600; }
        nav a:hover, nav a:focus-visible { color: var(--accent); }
        h1 { font-size: 28px; line-height: 1.25; margin: 32px 0 4px; }
        .updated { color: var(--muted); font-size: 14px; margin: 0 0 24px; }
        h2 { font-size: 19px; margin: 32px 0 8px; }
        h3 { font-size: 16px; margin: 24px 0 4px; }
        code { font: 14px/1.5 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; overflow-wrap: anywhere; }
        p, li { overflow-wrap: anywhere; }
        ul { padding-left: 20px; }
        a { color: var(--accent); }
        footer { margin-top: 48px; padding-top: 16px; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
    </style>
</head>
<body>
<div class="wrap">
    <header>
        <a class="brand" href="?lang={{ $lang }}{{ $appQuery }}">Deamon for {{ $brand }}</a>
        <nav aria-label="{{ $lang === 'en' ? 'Pages' : 'Sayfalar' }}">
            @foreach (['privacy', 'terms', 'support'] as $p)
                <a href="{{ route('deamon-mcp.legal', ['page' => $p, 'lang' => $lang] + $appParams) }}" @if ($p === $page) aria-current="page" @endif>{{ $labels[$p] }}</a>
            @endforeach
            <a href="{{ route('deamon-mcp.legal', ['page' => $page, 'lang' => $other] + $appParams) }}" lang="{{ $other }}">{{ $labels['switch'] }}</a>
        </nav>
    </header>
    <main>
        <h1>@yield('title')</h1>
        <p class="updated">{{ $labels['updated'] }}</p>
        @yield('content')
    </main>
    <footer>Mehmet Emin İnci (CodRon) · Kuruköprü Mah., Seyhan / Adana, Türkiye · <a href="mailto:info@codron.co">info@codron.co</a></footer>
</div>
</body>
</html>
