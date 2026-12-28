@php use App\Models\SiteOrder; @endphp
@if ($orders->isEmpty() && ! $filtersActive)
    <div class="empty-panel">
        <h2>{{ __('site_orders.empty.title') }}</h2>
        <p>{{ __('site_orders.empty.hint') }}</p>
    </div>
@elseif ($orders->isEmpty())
    <div class="empty-panel empty-panel-filtered">
        <h2>{{ __('site_orders.empty.filtered_title') }}</h2>
        <p>{{ __('site_orders.empty.filtered_hint', ['total' => $total]) }}</p>
        @include('ops.partials.filter-chips', ['chips' => $activeFilters, 'label' => __('ops.filter.active')])
        <div class="empty-panel-actions">
            <a class="btn btn-primary" href="{{ route('ops.site-orders.index') }}">{{ __('ops.actions.clear_filters') }}</a>
        </div>
    </div>
@else
    <div class="sites-table-wrap">
        <table class="ops-table market-table package-request-table">
            <thead>
                <tr>
                    <th>{{ __('site_orders.columns.site') }}</th>
                    <th>{{ __('site_orders.columns.customer') }}</th>
                    <th>{{ __('site_orders.columns.package') }}</th>
                    <th>{{ __('site_orders.columns.status') }}</th>
                    <th>{{ __('site_orders.columns.period_end') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($orders as $order)
                    <tr data-href="{{ route('ops.site-orders.show', $order) }}" tabindex="0" data-site-order="{{ $order->order_no }}">
                        <td class="market-name">
                            <a class="site-name" href="{{ route('ops.site-orders.show', $order) }}">{{ $order->site_name }}</a>
                            <span class="muted">{{ $order->host }}</span>
                        </td>
                        <td class="package-request-wanted is-plain is-wide" data-label="{{ __('site_orders.columns.customer') }}">
                            <span><span>{{ $order->customer_name }}</span><span class="muted">{{ $order->order_no }}</span></span>
                        </td>
                        <td class="is-plain" data-label="{{ __('site_orders.columns.package') }}"><span>{{ $order->package?->name ?? __('ops.none') }} <span class="muted">{{ __('site_packages.periods.'.$order->period) }}</span></span></td>
                        <td class="is-status" data-label="{{ __('site_orders.columns.status') }}">
                            <span class="site-order-chips">@include('ops.site-orders._status', ['status' => $order->status])
                            @if ($order->deletion_pending_at !== null)
                                <span class="status-chip status-warning">{{ __('site_orders.statuses.deletion_pending') }}</span>
                            @endif
                            </span>
                        </td>
                        <td @class(['is-end', 'is-blank' => $order->period_end === null]) data-label="{{ __('site_orders.columns.period_end') }}">{{ $order->period_end?->format('d.m.Y') ?? __('ops.none') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @include('ops.partials.pagination', ['paginator' => $orders, 'label' => __('site_orders.pagination')])
@endif
