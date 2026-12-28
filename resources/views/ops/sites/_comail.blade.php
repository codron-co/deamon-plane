@php
    /** @var \App\Models\Site $site */
    $canEditComail = $canEdit ?? false;
    $comailServer = $comailServer ?? \App\Models\MailServer::comail();
    $mailPackages = $mailPackages ?? \App\Models\MailPackage::query()->orderBy('sort')->get();
    $comailRows = $site->relationLoaded('comailDomains') ? $site->comailDomains : $site->comailDomains()->get();
    $currentPackage = \App\Models\MailPackage::forSite($site);
    $availableComail = $comailServer
        ? array_values(array_diff(\App\Services\Comail\ComailDomainProvisioner::eligibleHosts($site), $comailRows->pluck('domain')->all()))
        : [];
    $comailRateLimits = app(\App\Services\Comail\ComailRateLimits::class);
    $comailState = $site->comailConfigureState();
    $comailReason = (string) ($site->comail_configure_error ?? '');
    $comailReasonKey = str_starts_with($comailReason, 'http_') ? 'http_error' : $comailReason;
    $comailReasonLabel = $comailReason === ''
        ? ''
        : (\Illuminate\Support\Facades\Lang::has("mail.configure_state.reasons.$comailReasonKey")
            ? __("mail.configure_state.reasons.$comailReasonKey").(str_starts_with($comailReason, 'http_') ? ' '.substr($comailReason, 5) : '')
            : $comailReason);
@endphp

<article class="site-card site-operation" id="site-comail" aria-labelledby="site-comail-heading">
    <div class="site-card-head">
        <h3 id="site-comail-heading">{{ __('comail.site.title') }} @include('ops.dashboard._hint', ['text' => __('comail.site.hint')])</h3>
        <span class="status-chip" data-comail-package="{{ $currentPackage->slug }}">{{ $currentPackage->name }}</span>
        @if ($comailState !== 'none')
            <span class="status-chip" data-comail-configure-state="{{ $comailState }}">{{ __('mail.configure_state.'.$comailState) }}</span>
        @endif
    </div>

    @php
        $comailSubscription = $site->mailSubscription()->with('mailPackage')->first();
        $comailGraceDays = \App\Models\BillingSetting::current()->graceDays();
    @endphp
    <p class="site-note" data-comail-subscription="{{ $comailSubscription?->status ?? 'none' }}">
        {{ __('billing.site.subscription') }}:
        @if ($comailSubscription)
            <span class="status-chip {{ $comailSubscription->status === 'active' ? 'status-active' : '' }}">{{ __('billing.subscription_statuses.'.$comailSubscription->status) }}</span>
            {{ $comailSubscription->mailPackage?->name }} · {{ __('billing.periods.'.$comailSubscription->period) }}
            @if ($comailSubscription->current_period_end)
                · {{ __('billing.site.period_end', ['date' => $comailSubscription->current_period_end->format('Y-m-d')]) }}
            @endif
            @if ($comailSubscription->status === 'grace')
                · {{ __('billing.site.grace_until', ['date' => $comailSubscription->graceEndsAt($comailGraceDays)?->format('Y-m-d')]) }}
            @endif
        @else
            <span class="muted">{{ __('billing.site.none') }}</span>
        @endif
        · <a href="{{ route('ops.billing.orders.index', ['site' => $site->id]) }}">{{ __('billing.site.orders') }}</a>
    </p>

    @if (! $comailServer)
        <p class="muted" data-comail-no-server>
            {{ __('comail.site.no_server') }}
            <a href="{{ route('ops.mail-servers.index') }}">{{ __('ops.nav.mail_servers') }}</a>
        </p>
    @else
        @if ($comailState === 'failed')
            <p class="ops-alert ops-alert-warning" role="status" data-comail-configure-error>
                {{ __('mail.configure_state.failed') }}@if ($comailReasonLabel !== '') ({{ $comailReasonLabel }})@endif
                · {{ $site->comail_configure_failed_at?->diffForHumans() }}
                @if (filled($site->comail_configure_message))
                    <br>{{ __('mail.configure_state.cms_said', ['message' => $site->comail_configure_message]) }}
                @endif
            </p>
        @endif

        @if ($canEditComail)
            <form method="POST" action="{{ route('ops.sites.comail.package', $site) }}" class="ops-form" data-ops-pending>
                @csrf
                <div class="site-operation-line">
                    <div class="field">
                        <label class="field-label" for="site_comail_package">{{ __('comail.site.package') }}</label>
                        <select id="site_comail_package" class="field-input" name="mail_package_id">
                            <option value="">{{ __('comail.site.package_default', ['name' => \App\Models\MailPackage::default()->name]) }}</option>
                            @foreach ($mailPackages as $mailPackage)
                                <option value="{{ $mailPackage->id }}" @selected((string) $site->mail_package_id === (string) $mailPackage->id)>
                                    {{ $mailPackage->name }}@unless ($mailPackage->is_active) ({{ __('comail.packages.inactive_badge') }})@endunless
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('comail.site.package_save') }}</button>
                </div>
            </form>
        @endif

        @error('rate_limit_override') <p class="field-error" role="alert">{{ $message }}</p> @enderror

        @if ($comailRows->isEmpty())
            <p class="muted">{{ __('comail.site.empty') }}</p>
        @else
            <div class="sites-table-wrap">
                <table class="ops-table" data-comail-domains>
                    <thead>
                        <tr>
                            <th>{{ __('comail.site.columns.domain') }}</th>
                            <th>{{ __('comail.site.columns.status') }}</th>
                            <th>{{ __('comail.site.columns.dns') }}</th>
                            <th>{{ __('comail.site.columns.mx') }}</th>
                            <th>{{ __('comail.site.columns.rate_limit') }}</th>
                            @if ($canEditComail)
                                <th>{{ __('comail.site.columns.actions') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($comailRows as $row)
                            @php($summary = $row->dnsSummary())
                            <tr data-comail-domain="{{ $row->domain }}">
                                <td>
                                    <span class="site-name">{{ $row->domain }}</span>
                                    @if ($row->is_primary)
                                        <span class="status-chip">{{ __('comail.site.primary') }}</span>
                                    @endif
                                    @if (filled($row->last_error))
                                        <br><span class="muted">{{ \Illuminate\Support\Str::limit($row->last_error, 120) }}</span>
                                    @endif
                                </td>
                                <td><span class="status-chip" data-comail-status="{{ $row->status }}">{{ __('comail.statuses.'.$row->status) }}</span></td>
                                <td>
                                    @if ($row->dns_checked_at)
                                        <span class="status-chip" data-comail-dns="{{ $summary['ok'] }}/{{ $summary['total'] }}">{{ __('comail.site.dns_summary', ['ok' => $summary['ok'], 'total' => $summary['total']]) }}</span>
                                        <span class="muted">{{ $row->dns_checked_at->diffForHumans() }}</span>
                                    @else
                                        <span class="muted">{{ __('comail.site.dns_never') }}</span>
                                    @endif
                                </td>
                                <td><span class="status-chip" data-comail-mx="{{ $row->mxActive() ? 'active' : 'waiting' }}">{{ $row->mxActive() ? __('comail.site.mx_active') : __('comail.site.mx_waiting') }}</span></td>
                                <td id="comail-rate-limit-cell-{{ $row->id }}" class="comail-rate-limit" data-comail-rate-limit="{{ $comailRateLimits->effective($row, $currentPackage) }}">
                                    {{ $comailRateLimits->effective($row, $currentPackage) }}
                                    <span class="muted">{{ $row->rate_limit_override ? __('comail.site.rate_limit.own') : __('comail.site.rate_limit.package') }}</span>
                                    @if ($canEditComail)
                                        <details class="ops-action-menu ops-action-menu-compact" data-ops-action-menu>
                                            <summary class="ops-icon-btn" aria-label="{{ __('comail.site.rate_limit.edit', ['domain' => $row->domain]) }}" title="{{ __('comail.site.rate_limit.edit', ['domain' => $row->domain]) }}">
                                                <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="m10.75 3.25 2 2-7.5 7.5-2.5.5.5-2.5 7.5-7.5Z" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
                                            </summary>
                                            <form method="POST" action="{{ route('ops.sites.comail.rate-limit', [$site, $row]) }}" class="comail-rate-limit-form" data-ops-pending>
                                                @csrf
                                                @method('PUT')
                                                <label class="field-label" for="comail-rate-limit-{{ $row->id }}">{{ __('comail.site.rate_limit.label') }}</label>
                                                <p class="field-hint">{{ __('comail.site.rate_limit.hint', ['count' => $currentPackage->rateLimitPerHour()]) }}</p>
                                                <input id="comail-rate-limit-{{ $row->id }}" class="field-input" type="number" name="rate_limit_override" value="{{ $row->rate_limit_override }}" min="1" max="{{ \App\Models\MailPackage::RATE_LIMIT_MAX }}" placeholder="{{ $currentPackage->rateLimitPerHour() }}">
                                                <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save_changes') }}</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                                @if ($canEditComail)
                                    <td class="ops-table-actions">
                                        <form method="POST" action="{{ route('ops.sites.comail.dns.check', [$site, $row]) }}" data-ops-pending>
                                            @csrf
                                            <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('comail.site.check_dns') }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('ops.sites.comail.dns.apply', [$site, $row]) }}" data-ops-pending>
                                            @csrf
                                            <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('comail.site.apply_dns') }}</button>
                                        </form>
                                        @unless ($row->mxActive())
                                            <form method="POST" action="{{ route('ops.sites.comail.activate', [$site, $row]) }}" data-ops-pending data-confirm="{{ __('comail.site.activate_confirm', ['domain' => $row->domain]) }}" data-confirm-title="{{ __('comail.site.activate_title') }}" data-confirm-label="{{ __('comail.site.activate') }}" data-confirm-danger="true">
                                                @csrf
                                                <button type="submit" class="btn btn-secondary btn-sm">{{ __('comail.site.activate') }}</button>
                                            </form>
                                        @endunless
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($comailRows->contains(fn ($row) => $row->status === \App\Models\SiteComailDomain::STATUS_ACTIVE))
            {{-- Mailbox list from mailcow, loaded after the page so the detail page never waits on it. --}}
            <div data-lazy-panel data-lazy-url="{{ route('ops.sites.comail.mailboxes.panel', $site) }}" aria-live="polite" aria-busy="true">
                <p class="site-note" data-lazy-loading>{{ __('sites.detail.panel_loading') }}</p>
                <p class="ops-alert" role="alert" data-lazy-error hidden>
                    {{ __('sites.detail.panel_failed') }}
                    <button type="button" class="btn btn-secondary btn-sm" data-lazy-retry>{{ __('sites.detail.panel_retry') }}</button>
                </p>
            </div>
        @endif

        @if ($canEditComail)
            <div class="site-operation-line">
                @if ($availableComail !== [])
                    <form method="POST" action="{{ route('ops.sites.comail.domains.store', $site) }}" class="ops-form" data-ops-pending>
                        @csrf
                        <div class="site-operation-line">
                            <div class="field">
                                <label class="field-label" for="site_comail_domain">{{ __('comail.site.add_domain') }}</label>
                                <select id="site_comail_domain" class="field-input" name="domain">
                                    @foreach ($availableComail as $host)
                                        <option value="{{ $host }}">{{ $host }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('comail.site.add_domain_button') }}</button>
                        </div>
                    </form>
                @endif
                @if ($comailRows->isNotEmpty())
                    <form method="POST" action="{{ route('ops.sites.comail.configure', $site) }}" data-ops-pending data-comail-configure-resend>
                        @csrf
                        <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('mail.configure_state.resend') }}</button>
                    </form>
                @endif
            </div>
        @endif

        {{-- Shared CoMail group: sites that manage each other's mailboxes (Super Admin sets it). --}}
        @php($comailSiblings = \App\Services\Comail\ComailDirectory::groupSiblings($site))
        @if ($comailSiblings->isNotEmpty())
            <p class="site-note" data-comail-share-group="{{ $site->comail_share_group }}">
                {{ __('comail.site.share.members') }}:
                @foreach ($comailSiblings as $sibling)
                    <a href="{{ route('ops.sites.show', $sibling) }}">{{ $sibling->name }}</a>@unless ($loop->last), @endunless
                @endforeach
            </p>
        @endif
        @if ($canEditComail)
            @can('ops.danger')
                <div class="site-operation-line" data-comail-share-form>
                    <form method="POST" action="{{ route('ops.sites.comail.share-group', $site) }}" class="ops-form" data-ops-pending>
                        @csrf
                        <div class="site-operation-line">
                            <div class="field">
                                <label class="field-label" for="site_comail_share_with">{{ __('comail.site.share.label') }} @include('ops.dashboard._hint', ['text' => __('comail.site.share.hint')])</label>
                                <input id="site_comail_share_with" class="field-input" type="text" name="share_with" placeholder="{{ __('comail.site.share.placeholder') }}" autocomplete="off">
                            </div>
                            <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('comail.site.share.join') }}</button>
                        </div>
                    </form>
                    @if ($comailSiblings->isNotEmpty())
                        <form method="POST" action="{{ route('ops.sites.comail.share-group', $site) }}" data-ops-pending data-confirm="{{ __('comail.site.share.leave_confirm') }}" data-confirm-title="{{ __('comail.site.share.leave') }}" data-confirm-label="{{ __('comail.site.share.leave') }}" data-confirm-danger="true">
                            @csrf
                            <input type="hidden" name="leave" value="1">
                            <button type="submit" class="btn btn-ghost btn-sm">{{ __('comail.site.share.leave') }}</button>
                        </form>
                    @endif
                </div>
            @endcan
        @endif
    @endif
</article>
