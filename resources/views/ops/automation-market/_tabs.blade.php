<nav class="site-package-tabs" aria-label="{{ __('automation_market.title') }}">
    <a href="{{ route('ops.automation-market.index') }}" @if ($active === 'listings') aria-current="page" @endif>{{ __('automation_market.tabs.listings') }}</a>
    <a href="{{ route('ops.automation-market.publishers') }}" @if ($active === 'publishers') aria-current="page" @endif>{{ __('automation_market.tabs.publishers') }}</a>
</nav>
