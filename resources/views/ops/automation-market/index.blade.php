@extends('layouts.ops')

@section('title', __('automation_market.title'))

@section('content_class', 'ops-content-wide')

@section('content')
    @include('ops.automation-market._tabs', ['active' => 'listings'])

    <div class="sites-page" data-ops-list>
        @if (($summary ?? null) !== null)
            <x-ops.metrics :label="__('automation_market.summary.label')" :columns="4">
                <x-ops.metric
                    :label="__('automation_market.summary.unverified')"
                    :value="$summary['unverified']"
                    :tone="$summary['unverified'] > 0 ? 'warning' : 'neutral'"
                    :href="route('ops.automation-market.index', ['status' => 'published', 'badge' => 'community'])"
                    icon="M8 4.5V8l2.2 1.6M8 14A6 6 0 1 0 8 2a6 6 0 0 0 0 12Z"
                    data-ops-list-view="unverified"
                />
                <x-ops.metric
                    :label="__('automation_market.summary.reports')"
                    :value="$summary['reports']"
                    :tone="$summary['reports'] > 0 ? 'danger' : 'neutral'"
                    :href="route('ops.automation-market.index', ['reports' => 'open'])"
                    icon="M3.5 14V2.5M3.5 3h8l-1.6 2.75L11.5 8.5h-8"
                    data-ops-list-view="reports"
                />
                <x-ops.metric
                    :label="__('automation_market.summary.published')"
                    :value="$summary['published']"
                    :href="route('ops.automation-market.index', ['status' => 'published'])"
                    icon="M2.5 6.5 3.6 3h8.8l1.1 3.5M3.5 7.5v6h9v-6M2.5 6.5c0 1.3 2.75 1.3 2.75 0 0 1.3 2.75 1.3 2.75 0 0 1.3 2.75 1.3 2.75 0 0 1.3 2.75 1.3 2.75 0"
                    data-ops-list-view="published"
                />
                <x-ops.metric
                    :label="__('automation_market.summary.hidden')"
                    :value="$summary['hidden']"
                    :href="route('ops.automation-market.index', ['status' => 'hidden'])"
                    icon="M2.5 2.5l11 11M6.6 6.7a2 2 0 0 0 2.7 2.7M4.3 4.6C2.9 5.5 1.9 6.9 1.5 8c.9 2.3 3.3 4.5 6.5 4.5 1.2 0 2.3-.3 3.2-.8M7 3.6c.3 0 .7-.1 1-.1 3.2 0 5.6 2.2 6.5 4.5-.2.6-.6 1.3-1.1 1.9"
                    data-ops-list-view="hidden"
                />
            </x-ops.metrics>
        @endif

        <form method="GET" action="{{ route('ops.automation-market.index') }}" class="ops-list-toolbar" data-ops-list-toolbar>
            <x-ops.search :label="__('automation_market.search')" :value="$filters['q']" />
            <x-ops.segment
                name="badge"
                :label="__('automation_market.filters.badge')"
                :options="['official' => __('automation_market.badges.official'), 'verified' => __('automation_market.badges.verified'), 'community' => __('automation_market.badges.community')]"
                :value="$filters['badge']"
            />
            <select name="status" class="field-input ops-filter" data-ops-list-filter aria-label="{{ __('automation_market.filters.status') }}">
                <option value="">{{ __('automation_market.filters.all_statuses') }}</option>
                @foreach (\App\Models\AutomationMarketListing::STATUSES as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ __('automation_market.statuses.'.$status) }}</option>
                @endforeach
            </select>
            <select name="reports" class="field-input ops-filter" data-ops-list-filter aria-label="{{ __('automation_market.filters.reports') }}">
                <option value="">{{ __('automation_market.filters.all_reports') }}</option>
                <option value="open" @selected($filters['reports'] === 'open')>{{ __('automation_market.filters.reports_open') }}</option>
            </select>
            <a class="btn btn-ghost btn-sm" href="{{ route('ops.automation-market.index') }}" data-ops-list-clear{{ $filtersActive ? '' : ' hidden' }}>{{ __('ops.actions.clear') }}</a>
        </form>

        <div class="ops-list-region" data-ops-list-region>
            @include('ops.automation-market._region')
        </div>
    </div>
@endsection
