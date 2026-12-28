@if ($listings->isEmpty() && ! $filtersActive)
    <div class="empty-panel">
        <h2>{{ __('automation_market.empty.title') }}</h2>
        <p>{{ __('automation_market.empty.hint') }}</p>
        <div class="empty-panel-actions">
            <a class="btn btn-ghost" href="{{ route('ops.automation-market.publishers') }}">{{ __('automation_market.tabs.publishers') }}</a>
        </div>
    </div>
@elseif ($listings->isEmpty())
    <div class="empty-panel empty-panel-filtered">
        <h2>{{ __('automation_market.empty.filtered_title') }}</h2>
        <p>{{ __('automation_market.empty.filtered_hint', ['total' => $total]) }}</p>
        @include('ops.partials.filter-chips', ['chips' => $activeFilters, 'label' => __('ops.filter.active')])
        <div class="empty-panel-actions">
            <a class="btn btn-primary" href="{{ route('ops.automation-market.index') }}">{{ __('ops.actions.clear_filters') }}</a>
        </div>
    </div>
@else
    <div class="sites-table-wrap">
        <table class="ops-table market-table">
            <thead>
                <tr>
                    <th>{{ __('automation_market.columns.name') }}</th>
                    <th>{{ __('automation_market.columns.publisher') }}</th>
                    <th>{{ __('automation_market.columns.badge') }}</th>
                    <th>{{ __('automation_market.columns.status') }}</th>
                    <th class="ops-num-col">{{ __('automation_market.columns.installs') }}</th>
                    <th class="ops-num-col">{{ __('automation_market.columns.reports') }}</th>
                    <th>{{ __('automation_market.columns.updated') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($listings as $listing)
                    <tr data-href="{{ route('ops.automation-market.show', $listing) }}" tabindex="0" data-market-listing="{{ $listing->id }}">
                        <td class="market-name">
                            <a class="site-name" href="{{ route('ops.automation-market.show', $listing) }}">{{ $listing->name }}</a>
                            <span class="muted">{{ $listing->summary }}</span>
                        </td>
                        <td class="market-publisher is-plain" data-label="{{ __('automation_market.columns.publisher') }}">
                            <span>{{ $listing->publisher }}</span>
                            @if ($listing->site?->name !== $listing->publisher)
                                <span class="muted">{{ $listing->site?->name ?? __('automation_market.site_deleted') }}</span>
                            @endif
                        </td>
                        <td class="is-plain is-end" data-label="{{ __('automation_market.columns.badge') }}">@include('ops.automation-market._badge', ['badge' => $listing->badge()])</td>
                        <td class="is-status" data-label="{{ __('automation_market.columns.status') }}">{{ __('automation_market.statuses.'.$listing->status()) }}</td>
                        <td class="ops-num-col" data-label="{{ __('automation_market.columns.installs') }}">{{ $listing->installs }}</td>
                        <td class="ops-num-col is-end {{ $listing->open_reports_count > 0 ? 'market-alert' : 'muted' }}" data-label="{{ __('automation_market.columns.reports') }}">{{ $listing->open_reports_count }}</td>
                        <td class="muted" data-label="{{ __('automation_market.columns.updated') }}">
                            <x-ops.freshness :at="$listing->version_published_at" :mark-stale="false" />
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @include('ops.partials.pagination', ['paginator' => $listings, 'label' => __('automation_market.pagination')])
@endif
