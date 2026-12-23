@extends('layouts.ops')

@section('title', __('instagram_live.title'))

@php
    $ready = $settings->isReady();
    $hint = $ready ? ($settings->open_to_all ? 'open' : 'limited') : 'missing';
@endphp

@section('content')
    <p class="page-lede">{{ __('instagram_live.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('instagram_live.state_label') }}</span>
        <span class="status-chip {{ $ready ? 'status-active' : '' }}">{{ __('instagram_live.state.'.($ready ? 'ready' : 'missing')) }}</span>
        <span class="ops-mail-state-hint">{{ __('instagram_live.state_hint.'.$hint) }}</span>
    </div>

    <div class="ops-form ops-form-stack">
        @if ($errors->any())
            <div class="ops-alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <article class="site-card ig-live-card">
            <h2>{{ __('instagram_live.sites.title') }}</h2>
            @if ($connections->isEmpty())
                <p class="site-note">{{ __('instagram_live.sites.empty') }}</p>
            @else
                <ul class="ig-live-sites">
                    @foreach ($connections as $connection)
                        <li>
                            <span>
                                <a href="{{ route('ops.sites.show', $connection->site) }}">{{ $connection->site->name }}</a>
                                <small class="muted">{{ __('instagram_live.sites.state.'.$connection->state) }}@if ($connection->username), {{ '@'.$connection->username }}@endif</small>
                            </span>
                            @if ($canEdit)
                                <form method="POST" action="{{ route('ops.instagram-live.sites') }}" data-ops-pending data-reload-on-success data-confirm="{{ __('instagram_live.sites.remove_confirm', ['site' => $connection->site->name]) }}" data-confirm-title="{{ __('instagram_live.sites.remove') }}" data-confirm-danger>
                                    @csrf
                                    <input type="hidden" name="site" value="{{ $connection->site_id }}">
                                    <input type="hidden" name="allowed" value="0">
                                    <button type="submit" class="btn btn-ghost btn-sm">{{ __('instagram_live.sites.remove') }}</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($canEdit)
                <form method="POST" action="{{ route('ops.instagram-live.sites') }}" class="ig-live-allow" data-ops-pending data-reload-on-success>
                    @csrf
                    <input type="hidden" name="allowed" value="1">
                    <select class="field-input" name="site" required aria-label="{{ __('instagram_live.fields.site') }}">
                        <option value="">{{ __('instagram_live.sites.pick') }}</option>
                        @foreach ($choices as $choice)
                            <option value="{{ $choice->id }}">{{ $choice->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('instagram_live.sites.allow') }}</button>
                </form>
            @endif
        </article>

        <form method="POST" action="{{ route('ops.instagram-live.update') }}" class="site-card ig-live-card" data-ops-pending data-reload-on-success>
            @csrf
            @method('PUT')
            <h2>{{ __('instagram_live.app.title') }}</h2>
            <p class="field-hint">{{ __('instagram_live.app.hint') }}</p>
            <div class="field">
                <label class="field-label" for="instagram-live-app-id">{{ __('instagram_live.fields.app_id') }}</label>
                <input id="instagram-live-app-id" class="field-input" type="text" inputmode="numeric" name="app_id" value="{{ old('app_id', $settings->app_id) }}" autocomplete="off" @disabled(! $canEdit)>
            </div>
            <div class="field">
                <label class="field-label" for="instagram-live-app-secret">{{ __('instagram_live.fields.app_secret') }}</label>
                <input id="instagram-live-app-secret" class="field-input" type="password" name="app_secret" value="" autocomplete="new-password" @disabled(! $canEdit)>
                <p class="field-hint">{{ __('instagram_live.fields.'.($settings->hasAppSecret() ? 'secret_saved' : 'secret_hint')) }}</p>
            </div>
            <div class="field">
                <input type="hidden" name="open_to_all" value="0">
                <label class="field-check"><input type="checkbox" name="open_to_all" value="1" @checked((bool) old('open_to_all', $settings->open_to_all)) @disabled(! $canEdit)> <span>{{ __('instagram_live.fields.open_to_all') }}</span></label>
                <p class="field-hint">{{ __('instagram_live.fields.open_hint') }}</p>
            </div>
            @if ($canEdit)
                <div class="form-actions"><button type="submit" class="btn btn-primary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('instagram_live.save') }}</button></div>
            @else
                <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
            @endif
        </form>

        <article class="site-card ig-live-card">
            <h2>{{ __('instagram_live.meta.title') }}</h2>
            @foreach ($addresses as $name => $address)
                <div class="field">
                    <label class="field-label" for="instagram-live-{{ $name }}">{{ __('instagram_live.meta.'.$name) }}</label>
                    <input id="instagram-live-{{ $name }}" class="field-input" type="text" value="{{ $address }}" readonly>
                </div>
            @endforeach
            <p class="site-note">{{ __('instagram_live.meta.scopes', ['scopes' => implode(', ', \App\Services\InstagramLive\FacebookGraph::SCOPES)]) }}</p>
        </article>
    </div>
@endsection
