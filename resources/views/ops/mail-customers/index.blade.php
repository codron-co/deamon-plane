@extends('layouts.ops')

@section('title', __('mail_customers.title'))

@section('content_class', 'ops-content-wide')

@section('actions')
    @can('create', \App\Models\Site::class)
        <a class="btn btn-primary btn-sm" href="{{ route('ops.mail-customers.create') }}">
            <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
            {{ __('mail_customers.new') }}
        </a>
    @endcan
@endsection

@section('content')
    <section class="plane-workspace mc-list" data-ops-list>
        <div class="ops-list-toolbar-row plane-toolbar">
            <form method="GET" action="{{ route('ops.mail-customers.index') }}" class="ops-list-toolbar" id="mail-customers-filter" data-ops-list-toolbar>
                <x-ops.search :label="__('mail_customers.search')" :value="$filters['q']" />
            </form>
            <x-ops.segment
                name="view"
                form="mail-customers-filter"
                :label="__('mail_customers.filters.view')"
                :options="collect(\App\Services\MailCustomers\MailCustomerList::VIEWS)->mapWithKeys(fn ($view) => [$view => __('mail_customers.views.'.$view)])->all()"
                :value="$filters['view']"
            />
        </div>
        <div class="ops-list-region" data-ops-list-region>
            @include('ops.mail-customers._region')
        </div>
    </section>
@endsection
