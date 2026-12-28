{{-- Account items shared by the sidebar user row and the header avatar. --}}
<a class="shell-dropdown__item" href="{{ route('ops.account.show') }}" role="menuitem">
    <x-ops.icon name="circle-user" class="shell-dropdown__icon" />
    {{ __('ops.user_menu.account') }}
</a>
<a class="shell-dropdown__item" href="{{ route('ops.account.preferences') }}" role="menuitem">
    <x-ops.icon name="sliders-horizontal" class="shell-dropdown__icon" />
    {{ __('ops.user_menu.preferences') }}
</a>
<div class="shell-dropdown__separator" role="separator"></div>
<div class="shell-dropdown__label shell-dropdown__label--muted">{{ __('ops.user_menu.language') }}</div>
@foreach (config('ops.locales', ['en', 'tr']) as $localeOption)
    <form method="POST" action="{{ route('ops.account.locale') }}" data-ops-native>
        @csrf
        <input type="hidden" name="locale" value="{{ $localeOption }}">
        <button type="submit" class="shell-dropdown__item" role="menuitemradio" aria-checked="{{ app()->getLocale() === $localeOption ? 'true' : 'false' }}">
            <x-ops.icon name="languages" class="shell-dropdown__icon" />
            {{ __('ops.locale.'.$localeOption) }}
            @if (app()->getLocale() === $localeOption)
                <x-ops.icon name="check" size="14" class="shell-dropdown__end" />
            @endif
        </button>
    </form>
@endforeach
