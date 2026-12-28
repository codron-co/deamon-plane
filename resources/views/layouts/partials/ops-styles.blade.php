{{-- Shared admin layer first (synced from the CMS by tools/sync-deamon-ui.mjs), then the Plane-only rules. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@100..900&family=Geist+Mono:wght@100..900&display=swap">
@foreach (['deamon/tokens', 'deamon/base', 'deamon/shell', 'deamon/components', 'deamon/pages', 'ops', 'ops-ui', 'plane-refresh', 'plane-admin', 'ops-mobile'] as $opsSheet)
    <link rel="stylesheet" href="{{ isset($opsAssetBase) ? $opsAssetBase.'/css/'.$opsSheet.'.css' : asset('css/'.$opsSheet.'.css') }}?v={{ filemtime(public_path('css/'.$opsSheet.'.css')) }}">
@endforeach
