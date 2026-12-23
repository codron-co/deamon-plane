@php
    use App\Services\MailCustomers\MailCustomerList;
    use App\Services\MailCustomers\MailCustomerState;
@endphp

@if ($customers->isEmpty())
    <div class="empty-panel {{ $filtersActive ? 'empty-panel-filtered' : '' }}">
        <h2>{{ __($filtersActive && $total > 0 ? 'mail_customers.empty.filtered_title' : 'mail_customers.empty.title') }}</h2>
        <p>{{ $filtersActive && $total > 0 ? __('mail_customers.empty.filtered_hint', ['total' => $total]) : __('mail_customers.empty.hint') }}</p>
        <div class="empty-panel-actions">
            @if ($filtersActive && $total > 0)
                <a class="btn btn-ghost" href="{{ route('ops.mail-customers.index') }}">{{ __('ops.actions.clear_filters') }}</a>
            @else
                @can('create', \App\Models\Site::class)
                    <a class="btn btn-primary" href="{{ route('ops.mail-customers.create') }}">{{ __('mail_customers.new') }}</a>
                @endcan
            @endif
        </div>
    </div>
@else
    <div class="sites-table-wrap">
        <table class="ops-table mc-table">
            <thead>
                <tr>
                    <th>{{ __('mail_customers.columns.customer') }}</th>
                    <th>{{ __('mail_customers.columns.domain') }}</th>
                    <th>{{ __('mail_customers.columns.package') }}</th>
                    <th>{{ __('mail_customers.columns.mailboxes') }}</th>
                    <th>{{ __('mail_customers.columns.storage') }}</th>
                    <th>{{ __('mail_customers.columns.dns') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($customers as $customer)
                    @php
                        $state = MailCustomerState::of($customer);
                        $missing = MailCustomerList::dnsMissing($customer);
                        $extra = max(0, $customer->comailDomains->count() - 1);
                        $measured = $customer->comail_usage_at !== null;
                    @endphp
                    <tr data-href="{{ route('ops.mail-customers.show', $customer) }}" tabindex="0" data-mail-customer="{{ $customer->id }}">
                        <td class="mc-cell-name">
                            <div class="mc-name">
                                <span class="site-identity-mark is-compact" aria-hidden="true">{{ mb_strtoupper(mb_substr($customer->name, 0, 1)) }}</span>
                                <div class="mc-name-text">
                                    <a class="site-name" href="{{ route('ops.mail-customers.show', $customer) }}">{{ $customer->name }}</a>
                                    <span class="mc-domain-small">{{ $customer->primary_domain }}</span>
                                </div>
                                @if ($state !== MailCustomerState::OPEN)
                                    @include('ops.mail-customers._state-chip')
                                @endif
                            </div>
                        </td>
                        <td class="mc-cell-domain">
                            <span class="mc-domain">{{ $customer->primary_domain }}</span>
                            @if ($extra > 0)
                                <span class="mc-more">{{ __('mail_customers.more_domains', ['count' => $extra]) }}</span>
                            @endif
                        </td>
                        <td class="mc-cell-package">{{ $customer->mailPackage?->name ?? __('mail_customers.no_package') }}</td>
                        <td class="mc-cell-boxes {{ $measured ? '' : 'is-unmeasured' }}">
                            @if ($measured)
                                <span class="mc-not-small">{{ $customer->comail_mailbox_count }} / {{ $customer->mailPackage?->mailbox_limit ?? '?' }}</span>
                                <span class="mc-only-small">{{ __('mail_customers.boxes', ['used' => $customer->comail_mailbox_count, 'limit' => $customer->mailPackage?->mailbox_limit ?? '?']) }}</span>
                            @else
                                <span class="mc-muted" title="{{ __('mail_customers.not_measured_hint') }}">{{ __('mail_customers.not_measured') }}</span>
                            @endif
                        </td>
                        <td class="mc-cell-storage">
                            @if ($measured)
                                @include('ops.mail-customers._storage')
                            @else
                                <span class="mc-muted" title="{{ __('mail_customers.not_measured_hint') }}">{{ __('mail_customers.not_measured') }}</span>
                            @endif
                        </td>
                        <td class="mc-cell-dns">
                            @if ($missing === null)
                                <span class="mc-muted">{{ __('mail_customers.not_measured') }}</span>
                            @elseif ($missing === 0)
                                <span class="status-chip status-ok">{{ __('mail_customers.dns.chip_ok') }}</span>
                            @else
                                <span class="status-chip status-warning">{{ __('mail_customers.dns.chip_missing', ['count' => $missing]) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @include('ops.partials.pagination', ['paginator' => $customers, 'label' => __('mail_customers.pagination')])
@endif
