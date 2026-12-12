@extends('layouts.ops')

@section('title', __('automation_market.publishers.title'))

@section('content_class', 'ops-content-wide')

@section('breadcrumbs')
    <a href="{{ route('ops.automation-market.index') }}">{{ __('automation_market.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('automation_market.publishers.title') }}</span>
@endsection

@section('content')
    @include('ops.automation-market._tabs', ['active' => 'publishers'])

    <div class="sites-page" data-ops-list>
        <form method="GET" action="{{ route('ops.automation-market.publishers') }}" class="ops-list-toolbar" data-ops-list-toolbar>
            <x-ops.search :label="__('automation_market.publishers.search')" :value="$search" />
            <x-ops.segment
                name="show"
                :label="__('automation_market.publishers.filter')"
                :options="['publishing' => __('automation_market.publishers.publishing'), 'official' => __('automation_market.publishers.official'), 'blocked' => __('automation_market.publishers.blocked_short')]"
                :value="$show"
            />
            <a class="btn btn-ghost btn-sm" href="{{ route('ops.automation-market.publishers') }}" data-ops-list-clear{{ $filtersActive ? '' : ' hidden' }}>{{ __('ops.actions.clear') }}</a>
        </form>

        <div class="ops-list-region" data-ops-list-region>
            @include('ops.automation-market._publishers')
        </div>
    </div>
@endsection
