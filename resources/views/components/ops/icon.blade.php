@props(['name', 'size' => 16])
{{-- Lucide icon inlined from resources/svg/lucide (the CMS admin draws the same set). Decorative: name the control, not the icon. --}}
@php
    static $opsIcons = [];
    if (! array_key_exists($name, $opsIcons)) {
        $opsIconFile = resource_path('svg/lucide/'.basename($name).'.svg');
        $opsIcons[$name] = is_file($opsIconFile) && preg_match('/<svg[^>]*>(.*)<\/svg>/s', (string) file_get_contents($opsIconFile), $opsIconMatch) === 1
            ? trim((string) preg_replace('/\s+/', ' ', $opsIconMatch[1]))
            : '';
    }
@endphp
<svg {{ $attributes->merge(['width' => $size, 'height' => $size]) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $opsIcons[$name] !!}</svg>
