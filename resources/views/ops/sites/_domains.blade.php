@php
    /** @var \App\Models\Site $site */
    $canEditDomains = $canEdit ?? false;
    $rows = $site->relationLoaded('domains') ? $site->domains : $site->domains()->get();
    $rows = $rows->sortBy(fn ($row) => $row->is_primary ? 0 : ($row->is_temporary ? 2 : 1))->values();
    $redirectHosts = $site->primaryRedirectHosts();
@endphp

<article class="site-card site-operation" id="site-domains" aria-labelledby="site-domains-heading" data-domains-panel>
    <div class="site-card-head">
        <h3 id="site-domains-heading">{{ __('sites.detail.domains') }} @include('ops.dashboard._hint', ['text' => __('sites.detail.domains_hint')])</h3>
    </div>

    <ul class="ops-ns-list" data-domain-list data-redirect-error-label="{{ __('sites.detail.domain_redirect_failed') }}">
        @forelse ($rows as $row)
            <li class="ops-ns-row">
                <span class="ops-host-copy">
                    <code>{{ $row->domain }}</code>
                    <button
                        type="button"
                        class="btn btn-ghost btn-sm"
                        data-copy-value="{{ $row->domain }}"
                        data-copied-label="{{ __('sites.detail.copied') }}"
                        aria-label="{{ __('sites.detail.copy_host', ['host' => $row->domain]) }}"
                    >{{ __('sites.detail.copy') }}</button>
                </span>
                <span>
                    @if ($row->is_primary)
                        {{ __('sites.detail.domain_primary') }}
                    @elseif ($row->is_temporary)
                        {{ __('sites.detail.domain_temp') }}
                    @elseif ($row->is_www)
                        {{ __('sites.detail.domain_www') }}
                    @else
                        {{ __('sites.detail.domain_alias') }}
                    @endif
                    ·
                    @if ($row->verified_at)
                        {{ __('domains.coolify.bound') }}
                    @else
                        {{ __('domains.coolify.unbound') }}
                    @endif
                    @if ($row->zonePending())
                        · <span class="status-chip">{{ __('sites.detail.domain_zone_pending') }}</span>
                    @endif
                </span>
                @if (! $row->is_primary && ! $row->is_temporary)
                    @php
                        $redirectOn = $row->redirectsToPrimary();
                        $redirectLabelId = 'site-domain-redirect-'.$row->id;
                    @endphp
                    <span class="site-domain-redirect" data-domain-redirect-row>
                        <span class="site-domain-redirect-text">
                            <span id="{{ $redirectLabelId }}">{{ __('sites.detail.domain_redirect_label') }}</span>
                            <span class="site-domain-redirect-hint" data-domain-redirect-hint @if (! $redirectOn || in_array($row->domain, $redirectHosts, true)) hidden @endif>{{ __('sites.detail.domain_redirect_pending_hint') }}</span>
                        </span>
                        <button
                            type="button"
                            class="site-switch"
                            role="switch"
                            aria-checked="{{ $redirectOn ? 'true' : 'false' }}"
                            aria-label="{{ __('sites.detail.domain_redirect_toggle', ['host' => $row->domain]) }}"
                            title="{{ $canEditDomains ? __('sites.detail.domain_redirect_toggle', ['host' => $row->domain]) : __('sites.detail.domain_redirect_readonly') }}"
                            data-domain-redirect-toggle
                            data-domain-redirect-url="{{ route('ops.sites.domains.redirect', [$site, $row]) }}"
                            data-domain-host="{{ $row->domain }}"
                            @disabled(! $canEditDomains)
                        ><span class="site-switch-thumb" aria-hidden="true"></span></button>
                    </span>
                @endif
                @if ($canEditDomains && ! $row->is_primary && ! $row->is_temporary && ! $row->is_www && ! str_starts_with((string) $row->domain, 'www.'))
                    <form
                        method="POST"
                        action="{{ route('ops.sites.domains.primary', [$site, $row]) }}"
                        class="ops-inline-form"
                        data-ops-pending
                        data-reload-on-success
                        data-domain-promote
                        data-confirm="{{ __('sites.detail.make_primary_confirm', ['host' => $row->domain, 'previous' => $site->primary_domain]) }}"
                        data-confirm-title="{{ __('sites.detail.make_primary_title') }}"
                        data-confirm-label="{{ __('sites.detail.make_primary') }}"
                        data-confirm-danger="false"
                    >
                        @csrf
                        <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('sites.detail.make_primary') }}</button>
                    </form>
                @endif
                @if ($canEditDomains && ! $row->is_primary && ! $row->is_temporary && $row->domain !== 'www.'.$site->primary_domain)
                    <form
                        method="POST"
                        action="{{ route('ops.sites.domains.destroy', [$site, $row]) }}"
                        class="ops-inline-form"
                        data-ops-pending
                        data-reload-on-success
                        data-domain-remove
                        data-confirm="{{ __('sites.detail.remove_domain_confirm', ['host' => $row->domain]) }}"
                        data-confirm-title="{{ __('sites.detail.remove_domain_title') }}"
                        data-confirm-label="{{ __('sites.detail.remove_domain') }}"
                        data-confirm-danger="true"
                    >
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('sites.detail.remove_domain') }}</button>
                    </form>
                @endif
            </li>
        @empty
            <li class="muted">{{ $site->primary_domain ?: __('ops.none') }}</li>
        @endforelse
    </ul>

    @foreach ($site->aliasZonesPending() as $pendingZone)
        <p class="site-note" data-domain-zone-pending="{{ $pendingZone['host'] }}">
            <strong>{{ $pendingZone['host'] }}</strong> — {{ __('sites.detail.domain_zone_pending') }}.
            {{ __('sites.detail.domain_zone_ns') }}:
            @foreach ($pendingZone['nameservers'] as $ns)
                <code>{{ $ns }}</code>@if (! $loop->last), @endif
            @endforeach
        </p>
    @endforeach

    @if ($canEditDomains)
        <form
            method="POST"
            action="{{ route('ops.sites.domains.store', $site) }}"
            class="ops-form"
            data-ops-pending
            data-domain-add
            data-reload-on-success
        >
            @csrf
            <div class="site-operation-line">
                <div class="field">
                    <label class="field-label" for="site_add_domain">{{ __('sites.detail.add_domain') }}</label>
                    <input
                        id="site_add_domain"
                        class="field-input"
                        type="text"
                        name="domain"
                        autocomplete="off"
                        maxlength="255"
                        placeholder="{{ __('sites.form.alias_placeholder') }}"
                        required
                    >
                </div>
                <button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">
                    {{ __('sites.detail.add_domain') }}
                </button>
            </div>
        </form>
    @endif
</article>
