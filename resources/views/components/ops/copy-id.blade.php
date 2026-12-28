@props([
    'value' => null,
    'label',
])

@php
    $filled = filled($value);
@endphp
<div {{ $attributes->class('ops-copy-id') }}>
    <dt>{{ $label }}</dt>
    <dd>
        @if ($filled)
            <code>{{ $value }}</code>
            <button
                type="button"
                class="ops-icon-btn ops-copy-btn" title="{{ __('sites.detail.copy') }}"
                data-copy-value="{{ $value }}"
                data-copied-label="{{ __('sites.detail.copied') }}"
                aria-label="{{ __('sites.detail.copy_named', ['label' => $label]) }}"
            ><x-ops.icon name="copy" size="14" /></button>
        @else
            <code>{{ __('ops.none') }}</code>
        @endif
    </dd>
</div>
