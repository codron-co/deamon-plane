@extends('layouts.ops')

@section('title', __('site_orders.title'))

@section('content_class', 'ops-content-wide')

@section('actions')
    <a class="ops-icon-btn" href="{{ route('ops.site-orders.settings') }}" aria-label="{{ __('site_orders.settings.title') }}" title="{{ __('site_orders.settings.title') }}">
        <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M2.5 4.5h6M11.5 4.5h2M2.5 11.5h2M7.5 11.5h6" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/><circle cx="10" cy="4.5" r="1.5" fill="none" stroke="currentColor" stroke-width="1.25"/><circle cx="6" cy="11.5" r="1.5" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
    </a>
    <a class="btn btn-primary btn-sm" href="{{ route('ops.site-orders.create') }}">
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
        {{ __('site_orders.create.title') }}
    </a>
@endsection

@section('content')
    @unless ($enabled)
        <p class="market-note" data-site-orders-off>{{ __('site_orders.off') }} <a href="{{ route('ops.site-orders.settings') }}">{{ __('site_orders.settings.title') }}</a></p>
    @endunless

    <div class="sites-page" data-ops-list>
        <form method="GET" action="{{ route('ops.site-orders.index') }}" class="ops-list-toolbar package-request-toolbar" data-ops-list-toolbar>
            <x-ops.search :label="__('site_orders.search')" :value="$filters['q']" />
            <details class="ops-action-menu ops-action-menu-compact package-request-filter" data-ops-action-menu>
                <summary class="ops-icon-btn" aria-label="{{ __('site_orders.filters.open') }}" title="{{ __('site_orders.filters.open') }}">
                    <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M2.5 3.5h11L9.5 8.4v4.1l-3 1.5V8.4L2.5 3.5Z" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                </summary>
                <fieldset class="ops-action-popover package-request-filter-menu">
                    <legend class="visually-hidden">{{ __('site_orders.filters.status') }}</legend>
                    @foreach (['', ...$statuses] as $value)
                        <label>
                            <input type="radio" name="status" value="{{ $value }}" data-ops-list-filter @checked($filters['status'] === $value)>
                            <span>{{ $value === '' ? __('ops.filter.all') : __('site_orders.statuses.'.$value) }}</span>
                        </label>
                    @endforeach
                </fieldset>
            </details>
            <noscript><button type="submit" class="btn btn-ghost btn-sm">{{ __('site_orders.filters.apply') }}</button></noscript>
            <a class="btn btn-ghost btn-sm" href="{{ route('ops.site-orders.index') }}" data-ops-list-clear{{ $filtersActive ? '' : ' hidden' }}>{{ __('ops.actions.clear') }}</a>
        </form>

        <div class="ops-list-region" data-ops-list-region>
            @include('ops.site-orders._region')
        </div>
    </div>
@endsection
