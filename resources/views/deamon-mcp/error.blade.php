@extends('deamon-mcp.layout')

@section('title', __('deamon_mcp.public.error_title'))

@section('content')
    <section class="guest-card" aria-labelledby="deamon-mcp-error-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ rtrim(\App\Support\PublicAppUrl::forAgents(), '/') }}/brand/deamon/icon.png" alt="" width="32" height="32">
            <div>
                <h1 id="deamon-mcp-error-heading">{{ __('deamon_mcp.public.error_title') }}</h1>
            </div>
        </div>
        <p class="guest-lede">{{ $message }}</p>
        @if ($returnUrl)
            <a class="btn btn-primary btn-block" href="{{ $returnUrl }}">{{ __('deamon_mcp.public.back') }}</a>
        @endif
    </section>
@endsection
