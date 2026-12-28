{{-- App header of the CMS admin (admin/partials/shell-header): menu trigger, area links, search, theme, account. --}}
@php($opsTopNav = \App\Support\OpsNavigation::topNav($opsSections))
<header class="shell-header" data-ui-header>
    <div class="shell-header__inner">
        <button
            type="button"
            class="shell-btn-outline shell-sidebar-trigger"
            data-slot="sidebar-trigger"
            data-sidebar-toggle
            data-sidebar-collapse-toggle
            aria-controls="admin-sidebar-panel"
            aria-expanded="true"
            aria-label="{{ __('ops.nav.toggle') }}"
            aria-keyshortcuts="Meta+B Control+B"
        >
            <x-ops.icon name="panel-left" class="shell-icon" />
        </button>
        <div class="shell-separator-v" data-orientation="vertical" role="none"></div>

        <nav class="shell-topnav" data-ui-topnav aria-label="{{ __('ops.nav.section_menu') }}">
            <div class="shell-topnav__menu" data-ui-dropdown>
                <button type="button" class="shell-btn-outline shell-topnav__trigger" data-ui-dropdown-trigger data-ui-dropdown-side="bottom" data-ui-dropdown-align="start" aria-haspopup="menu" aria-expanded="false" aria-label="{{ __('ops.nav.section_menu') }}">
                    <x-ops.icon name="menu" class="shell-icon" />
                </button>
                <div class="shell-dropdown" role="menu" hidden data-ui-dropdown-content>
                    @foreach ($opsTopNav as $item)
                        <a class="shell-dropdown__item{{ $item['active'] ? '' : ' shell-dropdown__item--muted' }}" role="menuitem" href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
                    @endforeach
                </div>
            </div>
            <div class="shell-topnav__links" data-ui-topnav-links>
                @foreach ($opsTopNav as $item)
                    <a class="shell-topnav__link{{ $item['active'] ? ' is-active' : '' }}" href="{{ $item['url'] }}" data-ui-topnav-link @if ($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
                @endforeach
                <div class="shell-topnav__more" data-ui-dropdown data-ui-topnav-more hidden>
                    <button type="button" class="shell-topnav__link shell-topnav__more-trigger" data-ui-dropdown-trigger data-ui-dropdown-side="bottom" data-ui-dropdown-align="end" aria-haspopup="menu" aria-expanded="false">{{ __('ops.nav.more') }}<x-ops.icon name="chevron-down" class="shell-icon" /></button>
                    <div class="shell-dropdown" role="menu" hidden data-ui-dropdown-content data-ui-topnav-more-list></div>
                </div>
            </div>
        </nav>

        <button type="button" class="shell-search" data-ops-palette-open aria-haspopup="dialog" aria-keyshortcuts="Meta+K Control+K" aria-label="{{ __('ops.nav.search') }}">
            <x-ops.icon name="search" class="shell-icon" />
            <span class="shell-search__text">{{ __('ops.nav.search') }}</span>
            <kbd class="shell-search__kbd" data-ui-shortcut-kbd><span class="shell-search__cmd">⌘</span>K</kbd>
        </button>

        <button
            type="button"
            class="shell-btn-ghost shell-btn-icon shell-header__icon-btn ops-shortcuts-trigger"
            data-ops-shortcuts-open
            aria-label="{{ __('ops.shortcuts.open') }}"
            data-ui-tooltip="{{ __('ops.shortcuts.title') }}"
            data-ui-tooltip-side="bottom"
            data-ui-tooltip-always
        >
            <x-ops.icon name="keyboard" class="shell-icon" />
        </button>

        <div class="shell-theme-switch" data-ui-dropdown data-ui-theme-switch data-ops-appearance-url="{{ route('ops.account.appearance') }}">
            <button type="button" class="shell-btn-ghost shell-btn-icon shell-header__icon-btn shell-theme-switch__trigger" data-ui-dropdown-trigger data-ui-dropdown-side="bottom" data-ui-dropdown-align="end" aria-haspopup="menu" aria-expanded="false" aria-label="{{ __('ops.user_menu.appearance') }}">
                <x-ops.icon name="sun" size="19" class="shell-theme-switch__sun" />
                <x-ops.icon name="moon" size="19" class="shell-theme-switch__moon" />
            </button>
            <div class="shell-dropdown" role="menu" hidden data-ui-dropdown-content>
                @foreach (\App\Enums\Appearance::cases() as $appearanceOption)
                    <button type="button" class="shell-dropdown__item" role="menuitemradio" aria-checked="false" data-ui-theme-value="{{ $appearanceOption->theme() }}" data-ops-appearance="{{ $appearanceOption->value }}">
                        {{ $appearanceOption->label() }}
                        <x-ops.icon name="check" size="14" class="shell-dropdown__end shell-theme-switch__check" />
                    </button>
                @endforeach
            </div>
        </div>

        <div class="shell-profile" data-ui-dropdown>
            <button type="button" class="shell-profile__trigger" data-ui-dropdown-trigger data-ui-dropdown-side="bottom" data-ui-dropdown-align="end" aria-haspopup="menu" aria-expanded="false" aria-label="{{ __('ops.user_menu.open') }}">
                @include('layouts.partials.avatar', ['shape' => 'circle'])
            </button>
            <div class="shell-dropdown shell-dropdown--profile" role="menu" hidden data-ui-dropdown-content>
                <div class="shell-dropdown__account">
                    <span class="shell-dropdown__account-name">{{ $opsUser?->name }}</span>
                    <span class="shell-dropdown__account-email">{{ $opsUser?->email }}</span>
                </div>
                <div class="shell-dropdown__separator" role="separator"></div>
                @include('layouts.partials.user-menu-items')
                <div class="shell-dropdown__separator" role="separator"></div>
                <button type="submit" form="ops-logout" class="shell-dropdown__item shell-dropdown__item--destructive" role="menuitem">
                    <x-ops.icon name="log-out" class="shell-dropdown__icon" />
                    {{ __('ops.user_menu.sign_out') }}
                </button>
            </div>
        </div>
    </div>
</header>
