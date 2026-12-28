@php
    use App\Models\SiteAgreement;
    use App\Models\SiteOrder;
    use App\Services\SitePackages\Money;

    $site = $order->site;
    $siteOpen = $site !== null && ! $site->trashed();
    $date = static fn ($at): string => $at?->format('d.m.Y') ?? __('ops.none');
    $payable = $order->status !== SiteOrder::CLOSED;
    $theme = $order->applied_theme ?? $choice?->theme?->theme_id;
    $fallback = $order->applied_theme === null ? $choice?->fallback : $order->theme_fallback;
@endphp

<header class="market-head">
    <div class="market-head-copy">
        <div class="market-chips">
            @include('ops.site-orders._status', ['status' => $order->status])
            @if ($order->deletion_pending_at !== null)
                <span class="status-chip status-warning">{{ __('site_orders.statuses.deletion_pending') }}</span>
            @endif
        </div>
        <p class="market-summary"><a href="{{ $order->url() }}" target="_blank" rel="noopener noreferrer">{{ $order->host }}</a></p>
    </div>
    <div class="market-actions">
        @if ($payable)
            <details class="ops-action-menu" data-ops-action-menu>
                <summary class="btn btn-ghost btn-sm">{{ __('site_orders.actions.payment') }}</summary>
                <div class="ops-action-popover ops-action-popover-form market-popover">
                    <form method="POST" action="{{ route('ops.site-orders.payment', $order) }}" class="ops-form" data-ops-pending data-ops-list-refresh="always">
                        @csrf
                        <div class="field">
                            <label class="field-label" for="site-order-payment-no">{{ __('site_orders.fields.payment_no') }}</label>
                            <input id="site-order-payment-no" class="field-input" name="payment_no" required minlength="3" maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" autocomplete="off" spellcheck="false">
                            <p class="field-hint">{{ __('site_orders.actions.payment_hint') }}</p>
                        </div>
                        <div class="field">
                            <label class="field-label" for="site-order-payment-period">{{ __('site_orders.fields.period') }}</label>
                            <select id="site-order-payment-period" class="field-input" name="period">
                                @foreach (SiteAgreement::PERIODS as $period)
                                    <option value="{{ $period }}" @selected($order->period === $period)>{{ __('site_packages.periods.'.$period) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_orders.actions.payment_save') }}</button>
                    </form>
                </div>
            </details>
        @endif
        @if ($order->status === SiteOrder::FAILED)
            <form method="POST" action="{{ route('ops.site-orders.retry', $order) }}" data-ops-pending data-ops-list-refresh="always">
                @csrf
                <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}" @disabled(! $enabled)>{{ __('site_orders.actions.retry') }}</button>
            </form>
        @endif
    </div>
</header>

@unless ($enabled)
    <p class="market-note" data-site-orders-off>{{ __('site_orders.off') }}</p>
@endunless
@if ($order->access_error !== null)
    <p class="market-note is-danger">{{ __($order->status === SiteOrder::SUSPENDED ? 'site_orders.detail.stop_failed' : 'site_orders.detail.start_failed', ['error' => $order->access_error]) }}</p>
@endif
@if ($order->mail_error !== null)
    <p class="market-note is-danger">{{ __('site_orders.detail.mail_failed', ['error' => $order->mail_error]) }}</p>
@endif
@if ($order->status === SiteOrder::GRACE)
    <p class="market-note">{{ __('site_orders.detail.grace', ['date' => $date($order->grace_ends_at)]) }}</p>
@endif
@if ($order->deletion_pending_at !== null)
    <p class="market-note is-danger">{{ __('site_orders.detail.deletion_pending', ['date' => $date($order->suspended_at)]) }}</p>
@endif

<div class="site-overview-grid market-grid">
    <div class="market-main">
        <article class="site-card" aria-labelledby="site-order-steps">
            <div class="site-card-head"><h3 id="site-order-steps">{{ __('site_orders.detail.steps') }}</h3></div>
            <ol class="market-steps">
                @foreach (SiteOrder::STEPS as $index => $name)
                    @php
                        $step = $order->step($name);
                        $state = $step['state'] ?? 'pending';
                        $finished = isset($step['finished_at']) ? \Illuminate\Support\Carbon::parse($step['finished_at']) : null;
                    @endphp
                    <li data-site-order-step="{{ $name }}" data-state="{{ $state }}">
                        <span class="market-step-number" aria-hidden="true">{{ $index + 1 }}</span>
                        <div>
                            <p class="market-step-title">{{ __('site_orders.steps.'.$name) }} <span class="muted">{{ __('site_orders.step_states.'.$state) }}@if ($state === 'done' && $finished !== null) · <span class="site-order-time">{{ $finished->timezone(config('app.timezone'))->format('d.m.Y H:i') }}</span>@endif</span></p>
                            @if ($state === 'failed' && ! empty($step['error']))
                                <p class="market-alert">{{ $step['error'] }}</p>
                            @elseif ($state === 'running')
                                <p>{{ __('site_orders.waiting.'.$name) }}</p>
                            @endif
                            @if (($step['attempts'] ?? 0) > 1)
                                <p>{{ __('site_orders.detail.attempts', ['count' => $step['attempts']]) }}</p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </article>

        <article class="site-card" aria-labelledby="site-order-payments">
            <div class="site-card-head"><h3 id="site-order-payments">{{ __('site_orders.detail.payments') }}</h3></div>
            @if ($order->payments->isEmpty())
                <p class="site-note">{{ __('site_orders.detail.no_payments') }}</p>
            @else
                <dl class="site-fact-list">
                    @foreach ($order->payments as $payment)
                        <div>
                            <dt>{{ $payment->created_at->format('d.m.Y') }}</dt>
                            <dd>
                                {{ $payment->total === null ? __('site_packages.no_price') : Money::short($payment->total, $payment->currency) }}
                                <span class="muted market-fact-link">{{ $payment->payment_no }} · {{ $date($payment->period_start) }} – {{ $date($payment->period_end) }}@if ($payment->source === SiteOrder::SOURCE_MANUAL) · {{ __('site_orders.sources.manual') }}@endif</span>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </article>
    </div>

    <div class="market-side">
        <article class="site-card" aria-labelledby="site-order-facts">
            <div class="site-card-head"><h3 id="site-order-facts">{{ __('site_orders.detail.order') }}</h3></div>
            <dl class="site-fact-list">
                <div><dt>{{ __('site_orders.columns.site') }}</dt><dd>@if ($siteOpen)<a href="{{ route('ops.sites.show', $site) }}">{{ $site->name }}</a>@else{{ $site === null ? __('site_orders.detail.no_site') : __('site_orders.detail.site_archived') }}@endif</dd></div>
                <div><dt>{{ __('site_orders.fields.order_no') }}</dt><dd>{{ $order->order_no }} <span class="muted market-fact-link">{{ __('site_orders.sources.'.$order->source) }}</span></dd></div>
                <div><dt>{{ __('site_orders.columns.package') }}</dt><dd>{{ $order->package?->name ?? __('ops.none') }} <span class="muted market-fact-link">{{ __('site_packages.periods.'.$order->period) }}</span></dd></div>
                <div><dt>{{ __('site_orders.detail.total') }}</dt><dd>{{ $order->total === null ? __('site_packages.no_price') : Money::short($order->total, $order->currency) }} @if ($order->total !== null)<span class="muted market-fact-link">{{ __('site_orders.detail.vat', ['rate' => $order->vat_rate]) }}</span>@endif</dd></div>
                <div><dt>{{ __('site_orders.detail.period') }}</dt><dd>{{ $date($order->period_start) }} – {{ $date($order->period_end) }}</dd></div>
                @if ($order->suspended_at !== null)
                    <div><dt>{{ __('site_orders.detail.suspended_at') }}</dt><dd>{{ $date($order->suspended_at) }}</dd></div>
                @endif
                <div>
                    <dt>{{ __('site_orders.detail.theme') }}</dt>
                    <dd data-site-order-theme="{{ $theme }}">
                        {{ $theme ?? __('site_orders.detail.no_theme') }}
                        @if ($fallback !== null)
                            <span class="muted market-fact-link" data-site-order-theme-fallback>{{ __('site_orders.theme_fallback.'.$fallback, ['theme' => $order->requested_theme]) }}</span>
                        @endif
                    </dd>
                </div>
                @if ($order->requested_modules)
                    <div><dt>{{ __('site_orders.detail.modules') }}</dt><dd>{{ implode(', ', $order->requested_modules) }}<span class="muted market-fact-link">{{ __('site_orders.detail.modules_hint') }}</span></dd></div>
                @endif
                @if ($order->custom_domain !== null)
                    <div><dt>{{ __('site_orders.detail.custom_domain') }}</dt><dd>{{ $order->custom_domain }}<span class="muted market-fact-link">{{ __('site_orders.detail.custom_domain_hint') }}</span></dd></div>
                @endif
            </dl>
        </article>

        <article class="site-card" aria-labelledby="site-order-customer">
            <div class="site-card-head"><h3 id="site-order-customer">{{ __('site_orders.columns.customer') }}</h3></div>
            <dl class="site-fact-list">
                <div><dt>{{ __('site_orders.fields.customer_name') }}</dt><dd>{{ $order->customer_name }}</dd></div>
                <div><dt>{{ __('site_orders.fields.customer_email') }}</dt><dd><a href="mailto:{{ $order->customer_email }}">{{ $order->customer_email }}</a></dd></div>
                @if ($order->customer_phone !== null)
                    <div><dt>{{ __('site_orders.fields.customer_phone') }}</dt><dd><a href="tel:{{ preg_replace('/[^0-9+]/', '', $order->customer_phone) }}">{{ $order->customer_phone }}</a></dd></div>
                @endif
            </dl>
        </article>
    </div>
</div>
