@extends('deamon-mcp.layout')

@section('title', __('deamon_mcp.public.title'))

@section('content')
    <section class="guest-card" aria-labelledby="deamon-mcp-heading">
        <div class="guest-brand">
            <img class="guest-mark" src="{{ rtrim(\App\Support\PublicAppUrl::forAgents(), '/') }}/brand/deamon/icon.png" alt="" width="32" height="32">
            <div>
                <h1 id="deamon-mcp-heading">
                    {{ $requester === 'ChatGPT' ? __('deamon_mcp.public.heading_chatgpt') : __('deamon_mcp.public.heading') }}
                </h1>
            </div>
        </div>
        <p class="guest-lede">{{ __('deamon_mcp.public.lede', ['app' => \Illuminate\Support\Str::ucfirst($requester)]) }}</p>

        @unless ($trusted)
            <div class="ops-alert" role="alert">{{ __('deamon_mcp.public.untrusted', ['host' => $requester]) }}</div>
        @endunless

        <form method="POST" action="{{ '/deamon/oauth/authorize/'.$authorization->id }}" class="ops-form">
            <input type="hidden" name="_form" value="{{ $formToken }}">
            <div class="field">
                <label class="field-label" for="deamon-mcp-site">{{ __('deamon_mcp.public.site_label') }}</label>
                <input id="deamon-mcp-site" class="field-input" type="text" name="site" value="{{ $address }}"
                    placeholder="{{ __('deamon_mcp.public.site_placeholder') }}" required autofocus autocomplete="url" inputmode="url"
                    autocapitalize="none" spellcheck="false" maxlength="255"
                    @if ($error) aria-invalid="true" aria-describedby="deamon-mcp-site-error" @endif>
                @if ($error)
                    <p class="field-error" id="deamon-mcp-site-error" role="alert">{{ $error }}</p>
                @else
                    <p class="field-hint">{{ __('deamon_mcp.public.site_hint') }}</p>
                @endif
            </div>
            <button type="submit" class="btn btn-primary btn-block">{{ __('deamon_mcp.public.continue') }}</button>
        </form>

        <p class="field-hint">{{ __('deamon_mcp.public.next_step') }}</p>
    </section>
@endsection
