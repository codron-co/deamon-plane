{{--
    Sidebar of the CMS admin (admin/partials/sidebar): inset card layout, icon mode, and the 288px sheet below 768px.
    Menu data: App\Support\OpsNavigation. data-theme-scope="dark": semi-dark puts only this element on the dark tokens.
--}}
<div
    id="admin-sidebar-panel"
    class="shell-sidebar ops-sidebar"
    data-admin-sidebar
    data-slot="sidebar"
    data-state="expanded"
    data-collapsible=""
    data-variant="inset"
    data-side="left"
    data-theme-scope="dark"
>
    <script>
        (() => {
            try {
                if (window.matchMedia('(min-width: 768px)').matches && localStorage.getItem('deamon-admin-sidebar-collapsed') === '1') {
                    const sidebar = document.currentScript.parentElement;
                    sidebar.dataset.state = 'collapsed';
                    sidebar.dataset.collapsible = 'icon';
                }
            } catch (error) {
                // Ignore storage errors.
            }
        })();
    </script>
    <div class="shell-sidebar__gap" data-slot="sidebar-gap"></div>
    <div class="shell-sidebar__container" data-slot="sidebar-container">
        <div class="shell-sidebar__inner" data-slot="sidebar-inner" data-sidebar-surface role="navigation" aria-label="{{ __('ops.nav.primary') }}">
            <div class="shell-sidebar__header" data-slot="sidebar-header">
                <ul class="shell-menu" data-slot="sidebar-menu" role="list">
                    <li class="shell-menu__item" data-slot="sidebar-menu-item">
                        <a class="shell-menu__button" data-slot="sidebar-menu-button" data-size="lg" href="{{ route('ops.fleet') }}">
                            <span class="shell-brand-tile" aria-hidden="true">
                                <img class="shell-brand-tile__mark" src="{{ asset('brand/deamon/icon.png') }}" alt="" width="32" height="32" decoding="sync">
                            </span>
                            <span class="shell-menu__text">
                                <span class="shell-menu__title">{{ __('ops.brand') }}</span>
                                <span class="shell-menu__subtitle">{{ __('ops.brand_sub') }}</span>
                            </span>
                        </a>
                    </li>
                </ul>
            </div>

            <div class="shell-sidebar__content" data-slot="sidebar-content" data-sidebar-content>
                @foreach ($opsSections as $section)
                    <div class="shell-sidebar__group" data-slot="sidebar-group" data-sidebar-section="{{ $section['key'] }}">
                        <div class="shell-sidebar__group-label" data-slot="sidebar-group-label">{{ $section['label'] }}</div>
                        <ul class="shell-menu" data-slot="sidebar-menu" role="list">
                            @foreach ($section['items'] as $item)
                                @if ($item['type'] === 'link')
                                    <li class="shell-menu__item" data-slot="sidebar-menu-item">
                                        @include('layouts.partials.sidebar-link', ['item' => $item])
                                    </li>
                                    @continue
                                @endif
                                @php($groupState = $item['active'] ? 'open' : 'closed')
                                <li class="shell-menu__item shell-collapsible" data-slot="sidebar-menu-item" data-state="{{ $groupState }}" data-sidebar-group="{{ $item['key'] }}">
                                    <button
                                        type="button"
                                        class="shell-menu__button"
                                        data-slot="sidebar-menu-button"
                                        data-state="{{ $groupState }}"
                                        data-parent-active="{{ $item['active'] ? 'true' : 'false' }}"
                                        data-sidebar-group-trigger
                                        data-ui-tooltip="{{ $item['label'] }}"
                                        aria-expanded="{{ $item['active'] ? 'true' : 'false' }}"
                                        aria-controls="sidebar-group-{{ $item['key'] }}"
                                    >
                                        <x-ops.icon :name="$item['icon']" class="shell-icon" />
                                        <span class="shell-menu__label" data-sidebar-group-label>{{ $item['label'] }}</span>
                                        <x-ops.icon name="chevron-right" class="shell-icon shell-chevron" />
                                    </button>
                                    <div id="sidebar-group-{{ $item['key'] }}" class="shell-collapsible__content" data-state="{{ $groupState }}" data-sidebar-group-panel @unless ($item['active']) hidden @endunless>
                                        <ul class="shell-menu-sub" data-slot="sidebar-menu-sub" role="list">
                                            @foreach ($item['items'] as $child)
                                                <li class="shell-menu-sub__item" data-slot="sidebar-menu-sub-item">
                                                    @include('layouts.partials.sidebar-link', ['item' => $child, 'level' => 'sub'])
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <div class="shell-sidebar__footer" data-slot="sidebar-footer">
                <ul class="shell-menu" data-slot="sidebar-menu" role="list">
                    <li class="shell-menu__item" data-slot="sidebar-menu-item" data-ui-dropdown data-sidebar-user-menu>
                        <button
                            type="button"
                            class="shell-menu__button"
                            data-slot="sidebar-menu-button"
                            data-size="lg"
                            data-ui-dropdown-trigger
                            data-ui-dropdown-side="right"
                            data-ui-dropdown-mobile-side="bottom"
                            data-ui-dropdown-align="end"
                            data-ui-dropdown-match-width
                            aria-haspopup="menu"
                            aria-expanded="false"
                            aria-controls="sidebar-user-menu-panel"
                        >
                            @include('layouts.partials.avatar', ['shape' => 'rounded'])
                            <span class="shell-menu__text">
                                <span class="shell-menu__title">{{ $opsUser?->name }}</span>
                                <span class="shell-menu__subtitle">{{ $opsUser?->opsRole()?->label() ?? __('ops.user_menu.no_role') }}</span>
                            </span>
                            <x-ops.icon name="chevrons-up-down" class="shell-icon shell-menu__trail" />
                        </button>
                        <div id="sidebar-user-menu-panel" class="shell-dropdown shell-dropdown--wide" role="menu" hidden data-ui-dropdown-content>
                            <div class="shell-dropdown__user">
                                @include('layouts.partials.avatar', ['shape' => 'rounded'])
                                <span class="shell-menu__text">
                                    <span class="shell-menu__title">{{ $opsUser?->name }}</span>
                                    <span class="shell-menu__subtitle">{{ $opsUser?->email }}</span>
                                </span>
                            </div>
                            <div class="shell-dropdown__separator" role="separator"></div>
                            @include('layouts.partials.user-menu-items')
                            <div class="shell-dropdown__separator" role="separator"></div>
                            {{-- The one sign-out form of the page; the header menu submits it by id. --}}
                            <form id="ops-logout" method="POST" action="{{ url('/logout') }}" data-ops-native>
                                @csrf
                                <button type="submit" class="shell-dropdown__item shell-dropdown__item--destructive" role="menuitem">
                                    <x-ops.icon name="log-out" class="shell-dropdown__icon" />
                                    {{ __('ops.user_menu.sign_out') }}
                                </button>
                            </form>
                        </div>
                    </li>
                </ul>
            </div>
            {{-- Before first paint: open groups and scroll position as the previous page in this tab left them. --}}
            <script>
                (() => {
                    const key = 'plane-admin-menu';
                    const content = document.currentScript.parentElement.querySelector('[data-sidebar-content]');
                    const groups = () => [...content.querySelectorAll('[data-sidebar-group]')];
                    try {
                        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
                        if (saved) {
                            groups().forEach((item) => {
                                if (item.dataset.state === 'open' || !saved.open.includes(item.dataset.sidebarGroup)) {
                                    return;
                                }
                                const trigger = item.querySelector('[data-sidebar-group-trigger]');
                                const panel = item.querySelector('[data-sidebar-group-panel]');
                                item.dataset.state = trigger.dataset.state = panel.dataset.state = 'open';
                                trigger.setAttribute('aria-expanded', 'true');
                                panel.hidden = false;
                            });
                            content.scrollTop = saved.top;
                        }
                    } catch (error) {
                        // The menu works without the saved state.
                    }
                    window.addEventListener('pagehide', () => {
                        try {
                            sessionStorage.setItem(key, JSON.stringify({
                                top: content.scrollTop,
                                open: groups().filter((item) => item.dataset.state === 'open').map((item) => item.dataset.sidebarGroup),
                            }));
                        } catch (error) {
                            // Ignore storage errors.
                        }
                    });
                })();
            </script>
        </div>
        <button type="button" class="shell-sidebar__rail" data-slot="sidebar-rail" data-sidebar-rail tabindex="-1" aria-label="{{ __('ops.nav.toggle') }}"></button>
    </div>
</div>
<div class="shell-sheet-overlay" data-sidebar-backdrop hidden aria-hidden="true"></div>
