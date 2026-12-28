@extends('layouts.ops')

@section('title', __('billing.orders.title'))

@section('content_class', 'ops-content-wide')

@section('actions')
    <a class="btn btn-ghost btn-sm" href="{{ route('ops.billing.settings.edit') }}">{{ __('billing.nav.settings') }}</a>
@endsection

@section('content')
    <p class="page-lede">{{ __('billing.orders.lede') }}</p>

    <div data-ops-list>
        <form method="GET" action="{{ route('ops.billing.orders.index') }}" class="ops-list-toolbar" data-ops-list-toolbar>
            <select name="status" class="field-input ops-filter" data-ops-list-filter aria-label="{{ __('billing.orders.filter_status') }}">
                <option value="">{{ __('billing.orders.all_statuses') }}</option>
                @foreach (\App\Models\MailOrder::STATUSES as $statusOption)
                    <option value="{{ $statusOption }}" @selected($status === $statusOption)>{{ __('billing.statuses.'.$statusOption) }}</option>
                @endforeach
            </select>
            <select name="method" class="field-input ops-filter" data-ops-list-filter aria-label="{{ __('billing.orders.filter_method') }}">
                <option value="">{{ __('billing.orders.all_methods') }}</option>
                @foreach (\App\Models\MailOrder::METHODS as $methodOption)
                    <option value="{{ $methodOption }}" @selected($method === $methodOption)>{{ __('billing.methods.'.$methodOption) }}</option>
                @endforeach
            </select>
            <a class="btn btn-ghost btn-sm ops-clear-filters" href="{{ route('ops.billing.orders.index') }}" data-ops-list-clear{{ $filtersActive ? '' : ' hidden' }}>{{ __('ops.actions.clear_filters') }}</a>
        </form>

        <div class="ops-list-region" data-ops-list-region>
            @include('ops.billing.orders._region')
        </div>
    </div>
@endsection
