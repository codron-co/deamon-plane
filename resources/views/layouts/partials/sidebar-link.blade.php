@php($isSub = ($level ?? 'top') === 'sub')
<a
    href="{{ $item['url'] }}"
    class="{{ $isSub ? 'shell-menu-sub__button' : 'shell-menu__button' }}"
    data-slot="{{ $isSub ? 'sidebar-menu-sub-button' : 'sidebar-menu-button' }}"
    data-sidebar-nav-link
    data-active="{{ $item['active'] ? 'true' : 'false' }}"
    @unless ($isSub) data-ui-tooltip="{{ $item['label'] }}" @endunless
    @if ($item['active']) aria-current="page" @endif
>
    @unless ($isSub)
        <x-ops.icon :name="$item['icon']" class="shell-icon" />
    @endunless
    <span class="shell-menu__label">{{ $item['label'] }}</span>
    @if ($item['badge'] === 'package-requests')
        @include('ops.site-packages._waiting-count')
    @endif
</a>
