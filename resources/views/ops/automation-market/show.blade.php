@extends('layouts.ops')

@section('title', $listing->name)

@section('content_class', 'ops-content-wide')

@section('breadcrumbs')
    <a href="{{ route('ops.automation-market.index') }}">{{ __('automation_market.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ $listing->name }}</span>
@endsection

@section('content')
    {{-- The same region swap as a list: an action answers in place, the page does not reload. --}}
    <div data-ops-list>
        <div class="ops-list-region" data-ops-list-region>
            @include('ops.automation-market._detail')
        </div>
    </div>
@endsection
