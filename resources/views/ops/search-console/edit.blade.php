@extends('layouts.ops')

@section('title', __('search_console.title'))

@php
    $state = $settings->state();
    $tone = ['connected' => 'status-active', 'broken' => 'status-error'][$state] ?? '';
@endphp

@section('content')
    <p class="page-lede">{{ __('search_console.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('search_console.state_label') }}</span>
        <span class="status-chip {{ $tone }}">{{ __('search_console.state.'.$state) }}</span>
        <span class="ops-mail-state-hint">{{ __('search_console.state_hint.'.$state) }}</span>
    </div>

    <div class="ops-form ops-form-stack">
        @if ($errors->any())
            <div class="ops-alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <article class="site-card form-card">
            <h2>{{ __('search_console.account.title') }}</h2>
            @if ($settings->hasConnection())
                <p class="site-note">
                    <strong>{{ $settings->account_email ?? __('search_console.account.unknown') }}</strong>
                    @if ($settings->connected_at)
                        · {{ __('search_console.account.since', ['time' => $settings->connected_at->format('d.m.Y H:i')]) }}
                    @endif
                </p>
            @else
                <p class="site-note">{{ __('search_console.account.none') }}</p>
            @endif

            @if ($settings->isConnected() && \App\Services\SearchConsole\SiteSearchConsole::cannotWrite())
                <p class="ops-alert" role="status">{{ __('search_console.account.read_only') }}</p>
            @endif

            @if ($settings->last_error)
                <p class="ops-alert" role="alert">
                    {{ __('search_console.account.last_error', ['time' => $settings->last_error_at?->format('d.m.Y H:i')]) }}
                    {{ \App\Http\Controllers\Ops\SearchConsoleSettingsController::errorText($settings->last_error) }}
                </p>
            @endif

            @if ($canEdit)
                @unless ($settings->isConfigured())
                    <p class="field-hint">{{ __('search_console.account.needs_client') }}</p>
                @endunless
                <div class="form-actions">
                    <form method="POST" action="{{ route('ops.search-console.connect') }}" data-ops-native>
                        @csrf
                        <button type="submit" class="btn {{ $state === 'connected' ? 'btn-secondary' : 'btn-primary' }}" @disabled(! $settings->isConfigured())>
                            {{ $settings->hasConnection() ? __('search_console.account.reconnect') : __('search_console.account.connect') }}
                        </button>
                    </form>
                    @if ($settings->hasConnection())
                        <form
                            method="POST"
                            action="{{ route('ops.search-console.disconnect') }}"
                            data-confirm="{{ __('search_console.account.disconnect_confirm') }}"
                            data-confirm-title="{{ __('search_console.account.disconnect_title') }}"
                            data-confirm-danger
                        >
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-ghost">{{ __('search_console.account.disconnect') }}</button>
                        </form>
                    @endif
                </div>
            @elseif ($canWrite)
                <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
            @endif
        </article>

        <form method="POST" action="{{ route('ops.search-console.update') }}">
            @csrf
            @method('PUT')
            <article class="site-card form-card">
                <h2>{{ __('search_console.client.title') }}</h2>
                <p class="field-hint">{{ __('search_console.client.hint') }}</p>

                <dl class="form-card-copy">
                    <x-ops.copy-id :label="__('search_console.fields.redirect_uri')" :value="$redirectUri" />
                </dl>

                <div class="field">
                    <label class="field-label" for="search-console-client-id">{{ __('search_console.fields.client_id') }}</label>
                    <input id="search-console-client-id" class="field-input" type="text" name="client_id" value="{{ old('client_id', $settings->client_id) }}" autocomplete="off" spellcheck="false" @disabled(! $canEdit)>
                    @if ($settings->hasConnection())
                        <p class="field-hint">{{ __('search_console.fields.client_id_hint') }}</p>
                    @endif
                </div>

                <div class="field">
                    <label class="field-label" for="search-console-client-secret">{{ __('search_console.fields.client_secret') }}</label>
                    <input id="search-console-client-secret" class="field-input" type="password" name="client_secret" value="" autocomplete="new-password" @disabled(! $canEdit)>
                    <p class="field-hint">{{ $settings->hasClientSecret() ? __('search_console.fields.secret_saved') : __('search_console.fields.client_secret_hint') }}</p>
                </div>

                @if ($canEdit)
                    <div class="form-actions">
                        <button type="submit" class="btn {{ $settings->isConfigured() ? 'btn-secondary' : 'btn-primary' }}">{{ __('ops.actions.save') }}</button>
                    </div>
                @endif
            </article>
        </form>
    </div>
@endsection
