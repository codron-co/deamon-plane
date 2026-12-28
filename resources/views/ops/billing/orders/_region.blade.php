@if ($orders->isEmpty())
    <p class="muted" data-billing-orders-empty>{{ __('billing.orders.empty') }}</p>
@else
    <div class="sites-table-wrap">
        <table class="ops-table" data-billing-orders>
            <thead>
                <tr>
                    <th>{{ __('billing.orders.columns.reference') }}</th>
                    <th>{{ __('billing.orders.columns.site') }}</th>
                    <th>{{ __('billing.orders.columns.package') }}</th>
                    <th>{{ __('billing.orders.columns.period') }}</th>
                    <th>{{ __('billing.orders.columns.amount') }}</th>
                    <th>{{ __('billing.orders.columns.method') }}</th>
                    <th>{{ __('billing.orders.columns.status') }}</th>
                    <th>{{ __('billing.orders.columns.created') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($orders as $order)
                    <tr data-href="{{ route('ops.billing.orders.show', $order) }}" tabindex="0" data-billing-order="{{ $order->reference }}">
                        <td><a class="site-name" href="{{ route('ops.billing.orders.show', $order) }}"><code>{{ $order->reference }}</code></a></td>
                        <td class="is-wide">{{ $order->site?->name ?? __('ops.none') }}</td>
                        <td>{{ $order->mailPackage?->name }}</td>
                        <td class="is-secondary">{{ __('billing.periods.'.$order->period) }}</td>
                        <td>{{ \App\Services\Billing\MailBilling::money($order->amount, $order->currency) }}</td>
                        <td>{{ __('billing.methods.'.$order->method) }}</td>
                        <td><span class="status-chip {{ $order->isPaid() ? 'status-active' : '' }}" data-billing-status="{{ $order->status }}">{{ __('billing.statuses.'.$order->status) }}</span></td>
                        <td class="muted">{{ $order->created_at?->diffForHumans() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $orders->links() }}
@endif
