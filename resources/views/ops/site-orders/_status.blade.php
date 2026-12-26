@php
    use App\Models\SiteOrder;

    $tone = match ($status) {
        SiteOrder::LAUNCHING => 'in_progress',
        SiteOrder::ACTIVE => 'ok',
        SiteOrder::GRACE => 'warning',
        SiteOrder::FAILED, SiteOrder::SUSPENDED => 'failed',
        default => 'unset',
    };
@endphp
<span class="status-chip status-{{ $tone }}" data-site-order-status="{{ $status }}">{{ __('site_orders.statuses.'.$status) }}</span>
