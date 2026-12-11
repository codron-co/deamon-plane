@extends('layouts.ops')

@section('title', __('trusted_ips.title'))

@section('actions')
    @if ($canWrite && $setting->exists)
        <form method="POST" action="{{ route('ops.trusted-ips.push') }}" data-ops-pending>
            @csrf
            <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('trusted_ips.push') }}</button>
        </form>
    @endif
@endsection

@section('content')
    <p class="page-lede">{{ __('trusted_ips.lede') }}</p>

    <form method="POST" action="{{ route('ops.trusted-ips.update') }}" class="ops-form ops-form-stack" data-reload-on-success data-trusted-ips-form>
        @csrf
        @method('PUT')

        @if ($errors->any())
            <p class="ops-alert" role="alert">{{ __('trusted_ips.form_errors') }}</p>
            <ul class="ops-alert-list">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <article class="site-card">
            <div class="field">
                <label class="field-label" for="trusted-ips-list">{{ __('trusted_ips.list.label') }}</label>
                <p class="field-hint">{{ __('trusted_ips.list.hint', ['max' => \App\Services\TrustedIps\TrustedAgentIpList::MAX_ENTRIES]) }}</p>
                <textarea id="trusted-ips-list" class="field-input field-textarea" name="list" rows="8" spellcheck="false" autocomplete="off" placeholder="212.154.90.79 Ofis" @disabled(! $canEdit)>{{ old('list', $listText) }}</textarea>
            </div>

            @if ($setting->exists)
                <dl class="site-fact-list is-compact">
                    <div><dt>{{ __('trusted_ips.facts.count') }}</dt><dd>{{ count($setting->ips()) }}</dd></div>
                    <div><dt>{{ __('trusted_ips.facts.updated') }}</dt><dd><x-ops.freshness :at="$setting->updated_at" :missing="__('ops.never')" :mark-stale="false" /></dd></div>
                    <div><dt>{{ __('trusted_ips.facts.updated_by') }}</dt><dd>{{ $setting->updatedBy?->email ?? __('ops.none') }}</dd></div>
                    <div><dt>{{ __('trusted_ips.facts.last_pushed') }}</dt><dd><x-ops.freshness :at="$setting->last_pushed_at" :missing="__('ops.never')" :mark-stale="false" /></dd></div>
                </dl>
            @else
                <p class="site-note">{{ __('trusted_ips.not_set') }}</p>
            @endif
        </article>

        @if ($setting->exists)
            <article class="site-card" data-trusted-ips-summary>
                <h2>{{ __('trusted_ips.rollout.title') }}</h2>
                <p class="field-hint">{{ __('trusted_ips.rollout.hint') }}</p>
                <p class="site-note">{{ __('trusted_ips.rollout.counts', $summary['counts']) }}</p>
                @if ($summary['failed'] !== [])
                    <p class="ops-alert ops-alert-warning" role="status">{{ __('trusted_ips.rollout.failed') }}</p>
                    <ul class="ops-alert-list">
                        @foreach ($summary['failed'] as $failed)
                            <li><a href="{{ route('ops.sites.show', $failed['id']) }}">{{ $failed['name'] }}</a> <span class="muted">{{ $failed['error'] }}</span></li>
                        @endforeach
                    </ul>
                @endif
                @if ($summary['cms_too_old'] !== [])
                    <p class="field-hint">{{ __('trusted_ips.rollout.cms_too_old') }}: {{ implode(', ', $summary['cms_too_old']) }}</p>
                @endif
            </article>
        @endif

        @if ($canEdit)
            <button type="submit" class="btn btn-primary">{{ __('trusted_ips.save') }}</button>
        @elseif ($canWrite)
            <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
        @endif
    </form>
@endsection
