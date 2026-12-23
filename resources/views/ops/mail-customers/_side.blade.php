@php
    use App\Services\MailCustomers\MailCustomerState;

    /** @var \App\Models\Site $site */
    $customer = $site;
    $closedDomains = $site->comailDomains->reject(fn ($row) => $row->isMailcowActive())->pluck('domain')->implode(', ');
    $isOpen = $site->mailIsOpen();
    $measured = $site->comail_usage_at !== null;
@endphp

<section class="site-card">
    <div class="site-card-head">
        <h2 class="mc-title">{{ __('mail_customers.state.title') }}</h2>
    </div>
    <p class="mc-text">{{ __('mail_customers.state.'.$state, ['domains' => $closedDomains]) }}</p>
    <div class="mc-actions">
        @if ($canWrite && $state !== MailCustomerState::OPEN)
            <form method="POST" action="{{ route('ops.mail-customers.open', $site) }}" data-ops-native data-ops-pending data-confirm="{{ __('mail_customers.state.open_confirm', ['domains' => $closedDomains]) }}" data-confirm-title="{{ __($isOpen ? 'mail_customers.state.open_title' : 'mail_customers.state.reopen') }}" data-confirm-label="{{ __($isOpen ? 'mail_customers.state.do_open' : 'mail_customers.state.reopen') }}" data-confirm-danger="false">
                @csrf
                <button type="submit" class="btn btn-primary btn-sm">{{ __($isOpen ? 'mail_customers.state.do_open' : 'mail_customers.state.reopen') }}</button>
            </form>
        @endif
        @if ($canDanger && $isOpen)
            <form method="POST" action="{{ route('ops.mail-customers.close', $site) }}" data-ops-native data-ops-pending data-confirm="{{ __('mail_customers.state.close_confirm', ['name' => $site->name]) }}" data-confirm-title="{{ __('mail_customers.state.close_title') }}" data-confirm-label="{{ __('mail_customers.state.do_close') }}" data-confirm-danger="true">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">{{ __('mail_customers.state.do_close') }}</button>
            </form>
        @elseif ($canDanger)
            <form method="POST" action="{{ route('ops.mail-customers.archive', $site) }}" data-ops-native data-ops-pending data-confirm="{{ __('mail_customers.state.archive_confirm', ['name' => $site->name]) }}" data-confirm-title="{{ __('mail_customers.state.archive_title') }}" data-confirm-label="{{ __('mail_customers.state.do_archive') }}" data-confirm-danger="true">
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm">{{ __('mail_customers.state.do_archive') }}</button>
            </form>
        @endif
    </div>
</section>

<section class="site-card">
    <div class="site-card-head">
        <h2 class="mc-title">{{ __('mail_customers.package.title') }}</h2>
        @if ($canWrite)
            <details class="ops-action-menu ops-action-menu-compact" data-ops-action-menu>
                <summary class="ops-icon-btn" aria-label="{{ __('mail_customers.package.edit') }}" title="{{ __('mail_customers.package.edit') }}">
                    <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="m3 13 .7-3L10.5 3.2l2.3 2.3L6 12.3 3 13Z" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/></svg>
                </summary>
                <div class="ops-action-popover mc-popover">
                    <form method="POST" action="{{ route('ops.mail-customers.package', $site) }}" data-ops-list-refresh data-ops-pending>
                        @csrf
                        <div class="field">
                            <label class="field-label" for="mc-side-package">{{ __('mail_customers.create.package') }}</label>
                            <select id="mc-side-package" class="field-input" name="mail_package_id" required>
                                @foreach ($packages as $package)
                                    <option value="{{ $package->id }}" @selected((string) $package->id === (string) $site->mail_package_id)>{{ $package->name }}</option>
                                @endforeach
                            </select>
                            <p class="field-hint">{{ __('mail_customers.package.save_hint') }}</p>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('mail_customers.package.save') }}</button>
                    </form>
                </div>
            </details>
        @endif
    </div>
    <p class="mc-text mc-strong">{{ $site->mailPackage?->name ?? __('mail_customers.no_package') }}</p>
    <dl class="mc-facts">
        <div><dt>{{ __('mail_customers.package.boxes') }}</dt><dd>
            @if ($measured) {{ $site->comail_mailbox_count }} / {{ $site->mailPackage?->mailbox_limit ?? '?' }} @else <span class="mc-muted" title="{{ __('mail_customers.not_measured_hint') }}">{{ __('mail_customers.not_measured') }}</span> @endif
        </dd></div>
        <div><dt>{{ __('mail_customers.package.storage') }}</dt><dd>
            @if ($measured) @include('ops.mail-customers._storage') @else <span class="mc-muted" title="{{ __('mail_customers.not_measured_hint') }}">{{ __('mail_customers.not_measured') }}</span> @endif
        </dd></div>
        @if ($site->mailPackage)
            <div><dt>{{ __('mail_customers.package.rate') }}</dt><dd>{{ $site->mailPackage->rateLimitPerHour() }}</dd></div>
        @endif
    </dl>
</section>

<section class="site-card">
    <div class="site-card-head">
        <h2 class="mc-title">{{ __('mail_customers.dns.title') }}</h2>
        @if ($canWrite)
            <div class="mc-head-actions">
                <form method="POST" action="{{ route('ops.mail-customers.dns.check', $site) }}" data-ops-list-refresh>
                    @csrf
                    <button type="submit" class="ops-icon-btn" aria-label="{{ __('mail_customers.dns.check') }}" title="{{ __('mail_customers.dns.check') }}">
                        <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="M13 8a5 5 0 1 1-1.5-3.6M13 2.5v2.6h-2.6" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                </form>
                <details class="ops-action-menu ops-action-menu-compact" data-ops-action-menu>
                    <summary class="ops-icon-btn" aria-label="{{ __('mail_customers.dns.add') }}" title="{{ __('mail_customers.dns.add') }}">
                        <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
                    </summary>
                    <div class="ops-action-popover mc-popover">
                        <form method="POST" action="{{ route('ops.mail-customers.domains.store', $site) }}" data-ops-list-refresh data-ops-pending>
                            @csrf
                            <div class="field">
                                <label class="field-label" for="mc-side-domain">{{ __('mail_customers.dns.add') }}</label>
                                <input id="mc-side-domain" class="field-input" name="domain" maxlength="253" required inputmode="url" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="mc-side-domain-hint">
                                <p class="field-hint" id="mc-side-domain-hint">{{ __('mail_customers.dns.add_hint') }}</p>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm">{{ __('mail_customers.dns.add_submit') }}</button>
                        </form>
                    </div>
                </details>
            </div>
        @endif
    </div>
    @foreach ($site->comailDomains as $row)
        @php($dns = $row->dns_checked_at === null ? null : $row->dnsSummary())
        <div class="mc-domain-block">
            <div class="mc-line">
                <span class="mc-domain">{{ $row->domain }}</span>
                @if ($dns === null)
                    <span class="mc-muted">{{ __('mail_customers.not_measured') }}</span>
                @else
                    <span class="status-chip {{ $dns['ok'] === $dns['total'] ? 'status-ok' : 'status-warning' }}">{{ __('mail_customers.dns.ok', $dns) }}</span>
                @endif
            </div>
            <div class="mc-line">
                <span class="mc-muted">{{ __('mail_customers.dns.mx') }}</span>
                <span>{{ $dns === null ? __('mail_customers.not_measured') : __($row->mxActive() ? 'mail_customers.dns.mx_comail' : 'mail_customers.dns.mx_other') }}</span>
            </div>
            @if ($site->comailDomains->count() > 1 && ! $row->isMailcowActive())
                <p class="mc-text mc-strong">{{ ucfirst(__('mail_customers.dns.closed')) }}</p>
            @endif
            @if (filled($row->last_error))
                <p class="mc-text mc-danger">{{ $row->last_error }}</p>
            @endif
        </div>
    @endforeach
</section>

<section class="site-card">
    <div class="site-card-head">
        <h2 class="mc-title">{{ __('mail_customers.managers.title') }}</h2>
        @if ($canWrite && $isOpen)
            <details class="ops-action-menu" data-ops-action-menu>
                <summary class="btn btn-ghost btn-sm">{{ __('mail_customers.managers.invite') }}</summary>
                <div class="ops-action-popover mc-popover">
                    <form method="POST" action="{{ route('ops.mail-customers.managers.store', $site) }}" data-mail-invite data-ops-native>
                        @csrf
                        <div class="field">
                            <label class="field-label" for="mc-invite-email">{{ __('mail_customers.managers.email') }}</label>
                            <input id="mc-invite-email" class="field-input" type="email" name="email" maxlength="190" required autocomplete="off" aria-describedby="mc-invite-hint">
                            <p class="field-hint" id="mc-invite-hint">{{ __('mail_customers.managers.hint') }}</p>
                        </div>
                        <div class="field">
                            <label class="field-label" for="mc-invite-name">{{ __('mail_customers.managers.name') }}</label>
                            <input id="mc-invite-name" class="field-input" name="name" maxlength="160" autocomplete="off">
                        </div>
                        <p class="field-error" role="alert" data-mail-invite-error hidden></p>
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('mail_customers.managers.submit') }}</button>
                    </form>
                </div>
            </details>
        @endif
    </div>
    @if ($managers->isEmpty())
        <p class="mc-text">{{ __($isOpen ? 'mail_customers.managers.empty' : 'mail_customers.managers.closed') }}</p>
    @else
        <ul class="mc-people">
            @foreach ($managers as $access)
                <li>
                    <div class="mc-person">
                        <strong>{{ $access->manager?->email }}</strong>
                        <span class="mc-muted">{{ $isOpen ? __('mail_customers.managers.statuses.'.$access->status(), ['at' => $access->invite_expires_at?->format('d.m.Y H:i')]) : __('mail_customers.managers.suspended') }}</span>
                    </div>
                    @if ($canWrite)
                        <div class="mc-head-actions">
                            @if ($isOpen && $access->accepted_at === null)
                                <form method="POST" action="{{ route('ops.mail-customers.managers.store', $site) }}" data-mail-invite data-ops-native>
                                    @csrf
                                    <input type="hidden" name="email" value="{{ $access->manager?->email }}">
                                    <button type="submit" class="ops-icon-btn" aria-label="{{ __('mail_customers.managers.resend') }}: {{ $access->manager?->email }}" title="{{ __('mail_customers.managers.resend') }}">
                                        <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="M6.8 9.2a2.6 2.6 0 0 0 3.7 0l2-2a2.6 2.6 0 0 0-3.7-3.7l-.8.8M9.2 6.8a2.6 2.6 0 0 0-3.7 0l-2 2a2.6 2.6 0 0 0 3.7 3.7l.8-.8" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>
                                    </button>
                                </form>
                            @endif
                            <form method="POST" action="{{ route('ops.mail-customers.managers.destroy', [$site, $access->mail_manager_id]) }}" data-ops-list-refresh data-confirm="{{ __('mail_customers.managers.revoke_confirm', ['email' => $access->manager?->email]) }}" data-confirm-title="{{ __('mail_customers.managers.revoke') }}" data-confirm-label="{{ __('mail_customers.managers.revoke') }}" data-confirm-danger="true">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ops-icon-btn" aria-label="{{ __('mail_customers.managers.revoke') }}: {{ $access->manager?->email }}" title="{{ __('mail_customers.managers.revoke') }}">
                                    <svg viewBox="0 0 16 16" width="15" height="15" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
                                </button>
                            </form>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
