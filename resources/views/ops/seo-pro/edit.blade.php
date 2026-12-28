@extends('layouts.ops')

@section('title', __('seo_pro.title'))

@php
    $usd = static fn (int $micros): string => '$'.number_format($micros / 1_000_000, 2, ',', '.');
    $lira = static fn (int $kurus): string => ($kurus < 0 ? '-' : '').\App\Services\SitePackages\Money::format(\App\Services\SitePackages\Money::toDecimal(abs($kurus)), 'TRY');
    $credits = static fn (?int $limit): string => $limit === null ? __('seo_pro.usage.unlimited') : number_format($limit, 0, ',', '.');
    $dataForSeo = $providers[\App\Models\SeoProProvider::DATAFORSEO];
    $dataState = match (true) {
        ! $dataForSeo->hasSecret() => 'missing',
        ! $dataForSeo->enabled => 'off',
        $dataForSeo->last_error === 'no_balance' => 'no_balance',
        default => null,
    };
    $cap = $settings->capMicros();
    // A total with a gap in it would be wrong, so there is none.
    $total = collect(['income_kurus', 'cost_kurus', 'profit_kurus'])
        ->mapWithKeys(static fn (string $key): array => [$key => in_array(null, array_column($usage, $key), true) ? null : array_sum(array_column($usage, $key))])->all();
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

    @if ($dataState !== null)
        <div class="ops-mail-state-row">
            <span class="ops-mail-state-title">{{ __('seo_pro.providers.dataforseo.name') }}</span>
            <span class="status-chip {{ $dataState === 'no_balance' ? 'status-error' : '' }}">{{ __('seo_pro.data_state.'.$dataState) }}</span>
            <span class="ops-mail-state-hint">{{ __('seo_pro.data_hint.'.$dataState) }}</span>
        </div>
    @endif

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
                <div class="field">
                    <label class="field-label" for="seo-pro-usd_try_rate">{{ __('seo_pro.fields.usd_try_rate') }}</label>
                    <input id="seo-pro-usd_try_rate" class="field-input" type="number" name="usd_try_rate" value="{{ old('usd_try_rate', $settings->usd_try_rate) }}" min="1" max="10000" step="0.0001" @disabled(! $canEdit)>
                </div>
            </div>
            <p class="field-hint">{{ __('seo_pro.cap_hint') }} {{ __('seo_pro.rate_hint') }}</p>
            <p class="field-hint">{{ __('seo_pro.worst_package', ['credits' => $credits($package['general']), 'live' => $credits($package['live']), 'cost' => $usd($package['worst_micros'])]) }}</p>
            @if ($canEdit)
                <div class="form-actions"><button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save') }}</button></div>
            @endif
        </form>
    </div>

    {{-- Wider than the forms: eight columns. --}}
    <article class="site-card push-card seo-pro-month">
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
                            <th>{{ __('seo_pro.usage.live_credits') }}</th>
                            <th>{{ __('seo_pro.usage.income') }}</th>
                            <th>{{ __('seo_pro.usage.cost') }}</th>
                            <th>{{ __('seo_pro.usage.profit') }}</th>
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
                                <td data-label="{{ __('seo_pro.usage.credits') }}">{{ $credits($row['credits']) }} / {{ $credits($row['limits']['general']) }}</td>
                                <td data-label="{{ __('seo_pro.usage.live_credits') }}">{{ $credits($row['live_credits']) }} / {{ $credits($row['limits']['live']) }}</td>
                                <td data-label="{{ __('seo_pro.usage.income') }}">{{ $row['income_kurus'] === null ? __('seo_pro.usage.no_price') : $lira($row['income_kurus']) }}</td>
                                <td data-label="{{ __('seo_pro.usage.cost') }}"><span>{{ $usd($row['cost_micros']) }}@if ($row['cost_kurus'] !== null) <small class="muted">{{ $lira($row['cost_kurus']) }}</small>@endif</span></td>
                                <td data-label="{{ __('seo_pro.usage.profit') }}">{{ $row['profit_kurus'] === null ? __('ops.none') : $lira($row['profit_kurus']) }}</td>
                                <td data-label="{{ __('seo_pro.usage.worst') }}">{{ $usd($row['worst_micros']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row">{{ __('seo_pro.usage.total') }}</th>
                            <td data-label="{{ __('seo_pro.usage.calls') }}">{{ number_format(array_sum(array_column($usage, 'calls')), 0, ',', '.') }}</td>
                            <td data-label="{{ __('seo_pro.usage.credits') }}">{{ number_format(array_sum(array_column($usage, 'credits')), 0, ',', '.') }}</td>
                            <td data-label="{{ __('seo_pro.usage.live_credits') }}">{{ $credits(array_sum(array_column($usage, 'live_credits'))) }}</td>
                            <td data-label="{{ __('seo_pro.usage.income') }}">{{ $total['income_kurus'] === null ? __('ops.none') : $lira($total['income_kurus']) }}</td>
                            <td data-label="{{ __('seo_pro.usage.cost') }}"><span>{{ $usd(array_sum(array_column($usage, 'cost_micros'))) }}@if ($total['cost_kurus'] !== null) <small class="muted">{{ $lira($total['cost_kurus']) }}</small>@endif</span></td>
                            <td data-label="{{ __('seo_pro.usage.profit') }}">{{ $total['profit_kurus'] === null ? __('ops.none') : $lira($total['profit_kurus']) }}</td>
                            <td data-label="{{ __('seo_pro.usage.worst') }}">{{ $usd(array_sum(array_column($usage, 'worst_micros'))) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="field-hint">{{ __('seo_pro.usage.hint') }}</p>
        @endif
    </article>
@endsection
