@extends('layouts.ops')

@section('title', __('push_gateway.title'))

@php
    $paused = $settings->isPaused();
    $sent = $summary['statuses']['sent'] ?? 0;
    $notSent = array_sum($summary['statuses']) - $sent;
@endphp

@section('content')
    <p class="page-lede">{{ __('push_gateway.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('push_gateway.state_label') }}</span>
        <span class="status-chip {{ $paused ? 'status-error' : 'status-active' }}" data-push-gateway-state="{{ $paused ? 'paused' : 'running' }}">{{ __('push_gateway.state.'.($paused ? 'paused' : 'running')) }}</span>
        <span class="ops-mail-state-hint">{{ $paused ? __('push_gateway.state_hint.paused', ['time' => $settings->paused_at->format('d.m.Y H:i')]) : __('push_gateway.state_hint.running') }}</span>
        @if ($canEdit)
            <form method="POST" action="{{ route('ops.push-gateway.pause') }}" data-ops-pending data-reload-on-success
                @unless ($paused) data-confirm="{{ __('push_gateway.pause.confirm') }}" data-confirm-title="{{ __('push_gateway.pause.title') }}" data-confirm-label="{{ __('push_gateway.pause.stop') }}" data-confirm-danger @endunless>
                @csrf
                @method('PUT')
                <input type="hidden" name="paused" value="{{ $paused ? 0 : 1 }}">
                <button type="submit" class="btn {{ $paused ? 'btn-primary' : 'btn-ghost' }} btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('push_gateway.pause.'.($paused ? 'resume' : 'stop')) }}</button>
            </form>
        @endif
    </div>

    <div class="ops-form ops-form-stack">
        @if ($errors->any())
            <div class="ops-alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
        @unless ($http2)
            <p class="ops-alert ops-alert-warning" role="status">{{ __('push_gateway.no_http2') }}</p>
        @endunless

        <article class="site-card push-card">
            <div class="site-card-head"><h2>{{ __('push_gateway.keys.title') }}</h2></div>
            @forelse ($credentials as $credential)
                @php($uses = $credential->apps()->count())
                <details class="site-technical-card push-details" data-push-key="{{ $credential->id }}">
                    <summary>
                        <span>
                            <strong>{{ $credential->label }}</strong>
                            <small>{{ __('push_gateway.kinds.'.$credential->kind) }}@if ($credential->environment) · {{ __('push_gateway.environments.'.$credential->environment) }}@endif · {{ __('push_gateway.keys.defined', ['last4' => $credential->last4]) }} · {{ trans_choice('push_gateway.keys.uses', $uses, ['count' => $uses]) }}</small>
                        </span>
                        <span class="site-disclosure-icon" aria-hidden="true"></span>
                    </summary>
                    @if ($canEdit)
                        <form method="POST" action="{{ route('ops.push-gateway.keys.replace', $credential) }}" enctype="multipart/form-data" class="ops-form push-form" data-ops-pending data-reload-on-success>
                            @csrf
                            @method('PUT')
                            <p class="field-hint">{{ __('push_gateway.keys.replace_hint') }}</p>
                            @include('ops.push-gateway._key-fields', ['kind' => $credential->kind, 'prefix' => 'replace-'.$credential->id, 'withEnvironment' => false])
                            <div class="form-actions">
                                <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('push_gateway.keys.replace') }}</button>
                            </div>
                        </form>
                        @if ($uses === 0)
                            <form method="POST" action="{{ route('ops.push-gateway.keys.destroy', $credential) }}" data-ops-pending data-reload-on-success data-confirm="{{ __('push_gateway.keys.delete_confirm', ['label' => $credential->label]) }}" class="push-form" data-confirm-title="{{ __('push_gateway.keys.delete') }}" data-confirm-danger>
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-ghost btn-sm">{{ __('push_gateway.keys.delete') }}</button>
                            </form>
                        @endif
                    @else
                        <p class="site-note">{{ __('ops.super_admin_only') }}</p>
                    @endif
                </details>
            @empty
                <p class="site-note">{{ __('push_gateway.keys.empty') }}</p>
            @endforelse
        </article>

        @if ($canEdit)
            @foreach (['apns', 'fcm'] as $kind)
                <details class="site-technical-card push-details" data-push-key-add="{{ $kind }}">
                    <summary>
                        <span><strong>{{ __('push_gateway.add.'.$kind) }}</strong><small>{{ __('push_gateway.add.'.$kind.'_hint') }}</small></span>
                        <span class="site-disclosure-icon" aria-hidden="true"></span>
                    </summary>
                    <form method="POST" action="{{ route('ops.push-gateway.keys.store') }}" enctype="multipart/form-data" class="ops-form push-form" data-ops-pending data-reload-on-success>
                        @csrf
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <div class="field">
                            <label class="field-label" for="add-{{ $kind }}-label">{{ __('push_gateway.fields.label') }}</label>
                            <input id="add-{{ $kind }}-label" class="field-input" type="text" name="label" required maxlength="80" autocomplete="off">
                        </div>
                        @include('ops.push-gateway._key-fields', ['kind' => $kind, 'prefix' => 'add-'.$kind, 'withEnvironment' => true])
                        <p class="field-hint">{{ __('push_gateway.add.secret_hint') }}</p>
                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('push_gateway.add.save') }}</button>
                        </div>
                    </form>
                </details>
            @endforeach
        @else
            <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
        @endif

        <article class="site-card push-card">
            <div class="site-card-head"><h2>{{ __('push_gateway.summary.title') }}</h2></div>
            @if ($summary['statuses'] === [])
                <p class="site-note">{{ __('push_gateway.summary.empty') }}</p>
            @else
                <p class="site-note">{{ __('push_gateway.summary.counts', ['sent' => number_format($sent, 0, ',', '.'), 'not_sent' => number_format($notSent, 0, ',', '.')]) }}</p>
                @include('ops.push-gateway._reasons', ['reasons' => $summary['reasons']])
            @endif
        </article>
    </div>
@endsection
