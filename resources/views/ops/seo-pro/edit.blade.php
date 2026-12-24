@extends('layouts.ops')

@section('title', __('seo_pro.title'))

@php
    $usd = static fn (int $micros): string => '$'.number_format($micros / 1_000_000, 2, ',', '.');
    $cap = $settings->capMicros();
    $state = match (true) {
        $cap === 0 => 'closed',
        $spentToday >= $cap => 'reached',
        default => 'open',
    };
@endphp

@section('content')
    <p class="page-lede">{{ __('seo_pro.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('seo_pro.today') }}</span>
        <span class="status-chip {{ ['open' => 'status-active', 'reached' => 'status-error'][$state] ?? '' }}">{{ $usd($spentToday) }} / {{ $usd($cap) }}</span>
        <span class="ops-mail-state-hint">{{ __('seo_pro.today_hint.'.$state) }}</span>
    </div>

    <div class="ops-form ops-form-stack">
        @if ($errors->any())
            <div class="ops-alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <article class="site-card push-card">
            <div class="site-card-head"><h2>{{ __('seo_pro.providers_title') }}</h2></div>
            @foreach ($providers as $account)
                @include('ops.seo-pro._provider')
            @endforeach
        </article>

        <form method="POST" action="{{ route('ops.seo-pro.update') }}" class="site-card form-card" data-ops-pending data-reload-on-success>
            @csrf
            @method('PUT')
            <h2>{{ __('seo_pro.cap_title') }}</h2>
            <div class="seo-pro-caps">
                @foreach (['daily_cap_usd', 'site_daily_cap_usd'] as $field)
                    <div class="field">
                        <label class="field-label" for="seo-pro-{{ $field }}">{{ __('seo_pro.fields.'.$field) }}</label>
                        <input id="seo-pro-{{ $field }}" class="field-input" type="number" name="{{ $field }}" value="{{ old($field, number_format($settings->{$field}, 2, '.', '')) }}" min="0" max="1000" step="0.01" required @disabled(! $canEdit)>
                    </div>
                @endforeach
            </div>
            <p class="field-hint">{{ __('seo_pro.cap_hint') }}</p>
            <p class="field-hint">{{ $package['credits'] === null ? __('seo_pro.worst_unlimited', ['cost' => $usd($package['worst_micros'])]) : __('seo_pro.worst_package', ['credits' => number_format($package['credits'], 0, ',', '.'), 'cost' => $usd($package['worst_micros'])]) }}</p>
            @if ($canEdit)
                <div class="form-actions"><button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save') }}</button></div>
            @endif
        </form>

        <article class="site-card push-card">
            <div class="site-card-head"><h2>{{ __('seo_pro.usage.title') }}</h2></div>
            @if ($usage === [])
                <p class="site-note">{{ __('seo_pro.usage.empty') }}</p>
            @else
                <div class="ops-table-wrap seo-pro-usage">
                    <table class="ops-table">
                        <thead>
                            <tr>
                                <th>{{ __('seo_pro.usage.site') }}</th>
                                <th>{{ __('seo_pro.usage.calls') }}</th>
                                <th>{{ __('seo_pro.usage.credits') }}</th>
                                <th>{{ __('seo_pro.usage.cost') }}</th>
                                <th>{{ __('seo_pro.usage.worst') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($usage as $row)
                                <tr>
                                    <td>
                                        @if ($row['site'] && ! $row['site']->trashed())
                                            <a href="{{ route('ops.sites.show', $row['site']) }}">{{ $row['site']->name }}</a>
                                        @else
                                            {{ $row['site']?->name ?? __('ops.none') }}
                                        @endif
                                    </td>
                                    <td data-label="{{ __('seo_pro.usage.calls') }}"><span>{{ number_format($row['calls'], 0, ',', '.') }}@if ($row['failed'] > 0) <small class="muted">{{ __('seo_pro.usage.failed', ['count' => $row['failed']]) }}</small>@endif</span></td>
                                    <td data-label="{{ __('seo_pro.usage.credits') }}">{{ number_format($row['credits'], 0, ',', '.') }} / {{ $row['limit'] === null ? __('seo_pro.usage.unlimited') : number_format($row['limit'], 0, ',', '.') }}</td>
                                    <td data-label="{{ __('seo_pro.usage.cost') }}">{{ $usd($row['cost_micros']) }}</td>
                                    <td data-label="{{ __('seo_pro.usage.worst') }}">{{ $usd($row['worst_micros']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <th scope="row">{{ __('seo_pro.usage.total') }}</th>
                                <td data-label="{{ __('seo_pro.usage.calls') }}">{{ number_format(array_sum(array_column($usage, 'calls')), 0, ',', '.') }}</td>
                                <td data-label="{{ __('seo_pro.usage.credits') }}">{{ number_format(array_sum(array_column($usage, 'credits')), 0, ',', '.') }}</td>
                                <td data-label="{{ __('seo_pro.usage.cost') }}">{{ $usd(array_sum(array_column($usage, 'cost_micros'))) }}</td>
                                <td data-label="{{ __('seo_pro.usage.worst') }}">{{ $usd(array_sum(array_column($usage, 'worst_micros'))) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p class="field-hint">{{ __('seo_pro.usage.hint') }}</p>
            @endif
        </article>
    </div>
@endsection
