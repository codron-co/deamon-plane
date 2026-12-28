@extends('layouts.ops')

@section('title', __('instagram.title'))

@section('actions')
    <a class="btn btn-ghost btn-sm" href="{{ route('ops.instagram-live.edit') }}">{{ __('instagram.live_link') }}</a>
    @if ($canWrite)
        <form method="POST" action="{{ route('ops.instagram.push') }}" data-ops-pending>
            @csrf
            <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('instagram.push') }}</button>
        </form>
    @endif
@endsection

@section('content')
    <p class="page-lede">{{ __('instagram.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('instagram.state_label') }}</span>
        <span class="status-chip {{ $settings->isReady() ? 'status-active' : '' }}">
            {{ $settings->isReady() ? __('instagram.state.ready') : __('instagram.state.missing') }}
        </span>
        <span class="ops-mail-state-hint">{{ $settings->isReady() ? __('instagram.state_hint.ready') : __('instagram.state_hint.missing') }}</span>
    </div>

    <div class="ops-form ops-form-stack">
        @if ($errors->any())
            <p class="ops-alert" role="alert">{{ __('instagram.form_errors') }}</p>
            <ul class="ops-alert-list">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <form method="POST" action="{{ route('ops.instagram.update') }}" class="site-card ig-live-card">
            @csrf
            @method('PUT')
            <h2>{{ __('instagram.app.title') }}</h2>
            <p class="field-hint">{{ __('instagram.app.hint') }}</p>

            <div class="field">
                <label class="field-label" for="instagram-app-id">{{ __('instagram.fields.app_id') }}</label>
                <p class="field-hint">{{ __('instagram.fields.app_id_hint') }}</p>
                <input id="instagram-app-id" class="field-input" type="text" inputmode="numeric" name="app_id" value="{{ old('app_id', $settings->app_id) }}" autocomplete="off" @disabled(! ($canEdit ?? false))>
            </div>

            <div class="field">
                <label class="field-label" for="instagram-app-secret">{{ __('instagram.fields.app_secret') }}</label>
                <p class="field-hint">{{ $settings->exists && $settings->hasAppSecret() ? __('instagram.fields.secret_saved') : __('instagram.fields.app_secret_hint') }}</p>
                <input id="instagram-app-secret" class="field-input" type="password" name="app_secret" value="" autocomplete="new-password" @disabled(! ($canEdit ?? false))>
            </div>

            @if ($canEdit ?? false)
                <div class="form-actions"><button type="submit" class="btn btn-primary">{{ __('instagram.save') }}</button></div>
            @elseif ($canWrite)
                <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
            @endif
        </form>

        <article class="site-card">
            <h2>{{ __('instagram.meta.title') }}</h2>
            <p class="field-hint">{{ __('instagram.meta.hint') }}</p>
            <dl class="form-card-copy">
                <x-ops.copy-id :label="__('instagram.meta.redirect_uri')" :value="$redirectUri" />
                <x-ops.copy-id :label="__('instagram.meta.data_deletion')" :value="$dataDeletionUrl" />
                <x-ops.copy-id :label="__('instagram.meta.privacy')" :value="$privacyUrl" />
                <x-ops.copy-id :label="__('instagram.meta.terms')" :value="$termsUrl" />
                <x-ops.copy-id :label="__('instagram.meta.deauthorize')" :value="$deauthorizeUrl" />
                <x-ops.copy-id :label="__('instagram.meta.deletion_request')" :value="$deletionRequestUrl" />
            </dl>
            <p class="site-note">{{ __('instagram.meta.scope') }}</p>
        </article>

        <article class="site-card">
            <h2>{{ __('instagram.rollout.title') }}</h2>
            <p class="site-note">
                {{ __('instagram.rollout.supported', ['count' => $supportedCount]) }}
                @if ($settings->last_pushed_at)
                    · {{ __('instagram.rollout.last_pushed', ['time' => $settings->last_pushed_at->diffForHumans()]) }}
                @endif
            </p>
            <p class="site-note">{{ __('instagram.rollout.connected', ['count' => $connectedSites->count()]) }}</p>
            @if ($connectedSites->isNotEmpty())
                <ul class="ops-alert-list">
                    @foreach ($connectedSites as $connectedSite)
                        <li><a href="{{ route('ops.sites.show', $connectedSite) }}">{{ $connectedSite->name }}</a> <span class="muted">{{ '@'.data_get($connectedSite->last_health_payload, 'instagram.username') }}</span></li>
                    @endforeach
                </ul>
            @endif
        </article>

        <article class="site-card">
            <h2>{{ __('instagram.requests.title') }}</h2>
            <p class="field-hint">{{ __('instagram.requests.hint') }}</p>
            @if ($deletionRequests->isEmpty())
                <p class="site-note">{{ __('instagram.requests.none') }}</p>
            @else
                <ul class="ops-alert-list">
                    @foreach ($deletionRequests as $deletionRequest)
                        <li>
                            {{ $deletionRequest->created_at->format('Y-m-d H:i') }} · {{ __('instagram.requests.type.'.$deletionRequest->type) }} · {{ $deletionRequest->confirmation_code }}
                            · <strong>{{ __('instagram.requests.status.'.$deletionRequest->status) }}</strong>
                            @if ($deletionRequest->note)
                                <span class="muted">{{ $deletionRequest->note }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </article>
    </div>
@endsection
