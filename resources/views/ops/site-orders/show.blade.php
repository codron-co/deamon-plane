@extends('layouts.ops')

@section('title', $order->site_name)

@section('content_class', 'ops-content-wide')

@section('breadcrumbs')
    <a href="{{ route('ops.site-orders.index') }}">{{ __('site_orders.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ $order->order_no }}</span>
@endsection

@section('content')
    {{-- The same region swap as a list: retry and payment answer in place. --}}
    <div data-ops-list data-site-order-page>
        <div class="ops-list-region" data-ops-list-region>
            @include('ops.site-orders._detail')
        </div>
    </div>
@endsection
