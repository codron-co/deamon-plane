@extends('layouts.ops')

@section('title', $site->name)

@section('content_class', 'ops-content-wide')

@section('breadcrumbs')
    <a href="{{ route('ops.mail-customers.index') }}">{{ __('mail_customers.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ $site->name }}</span>
@endsection

@section('actions')
    @if ($portalUrl !== null && ! $site->trashed())
        <a class="btn btn-ghost btn-sm" href="{{ $portalUrl }}" target="_blank" rel="noopener">{{ __('mail_customers.show.view_portal') }}</a>
    @endif
@endsection

@section('content')
    <div class="site-hero mc-hero">
        <div class="site-hero-main">
            <span class="site-identity-mark" aria-hidden="true">{{ mb_strtoupper(mb_substr($site->name, 0, 1)) }}</span>
            <div class="site-identity-copy">
                <div class="site-title-row">
                    @include('ops.mail-customers._state-chip')
                    <span class="version-chip">{{ __('mail_customers.mail_only') }}</span>
                </div>
                <div class="site-domain-row">{{ $site->primary_domain }}</div>
            </div>
        </div>
    </div>

    @if ($site->trashed())
        <section class="site-card mc-form">
            <p class="mc-text">{{ __('mail_customers.show.archived') }}</p>
            @if ($canDanger)
                <form method="POST" action="{{ route('ops.mail-customers.restore', $site) }}" data-ops-native data-ops-pending>
                    @csrf
                    <button type="submit" class="btn btn-primary btn-sm">{{ __('mail_customers.show.restore') }}</button>
                </form>
            @else
                <p class="field-hint">{{ __('mail_customers.show.needs_super') }}</p>
            @endif
        </section>
    @else
        <a class="mc-jump" href="#mc-side">{{ __('mail_customers.show.jump_side') }}</a>
        <div class="mc-grid" data-ops-list data-mail-customer-page>
            <div class="mc-main">
                <div data-mail-customer-panel="{{ json_encode($panel, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}">
                    <p class="mc-text" hidden data-mail-panel-missing>{{ __('mail_customers.show.panel_missing') }}</p>
                </div>
            </div>
            <aside class="mc-side" id="mc-side">
                <section class="site-card" data-mail-invite-once hidden tabindex="-1" aria-live="polite">
                    <div class="site-card-head">
                        <h2 class="mc-title">{{ __('mail_customers.managers.once_title') }}</h2>
                        <button type="button" class="ops-icon-btn" data-mail-once-dismiss aria-label="{{ __('mail_customers.dismiss') }}" title="{{ __('mail_customers.dismiss') }}">
                            <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                        </button>
                    </div>
                    <p class="mc-text" data-mail-once-message></p>
                    @include('ops.mail-customers._once', ['url' => '', 'label' => __('mail_customers.managers.once_title')])
                    <p class="field-hint">{{ __('mail_customers.managers.once_hint') }}</p>
                </section>
                <div class="mc-side-region" data-ops-list-region>
                    @include('ops.mail-customers._side')
                </div>
            </aside>
        </div>
    @endif
@endsection

@section('scripts')
    @if (! $site->trashed())
        <link rel="stylesheet" href="{{ asset('css/mail-panel.css') }}?v={{ filemtime(public_path('css/mail-panel.css')) }}">
        <script src="{{ asset('js/mail-panel.js') }}?v={{ filemtime(public_path('js/mail-panel.js')) }}" defer></script>
        <script src="{{ asset('js/mail-customers.js') }}?v={{ filemtime(public_path('js/mail-customers.js')) }}" defer></script>
    @endif
@endsection
