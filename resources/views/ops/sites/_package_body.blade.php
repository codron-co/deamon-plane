@php
    use App\Models\SiteAgreement;
    use App\Services\SitePackages\ModuleCatalog;
    use App\Services\SitePackages\Money;
    use App\Services\SitePackages\SiteLimits;

    /** @var \App\Models\Site $site */
    /** @var \App\Models\SiteAgreement|null $agreement */
    /** @var \App\Services\SitePackages\SiteEntitlements|null $entitlements */
    $hasPackage = $entitlements !== null;
    $pushState = $agreement?->pushState();
    $pushClass = match ($pushState) {
        SiteAgreement::PUSH_IN_SYNC => 'ok',
        SiteAgreement::PUSH_FAILED => 'error',
        default => 'unknown',
    };
    $ended = $agreement?->ends_at !== null && $agreement->ends_at->endOfDay()->isPast();
    $date = static fn ($value): string => $value->format('d.m.Y');
@endphp

<div class="site-card-head">
    <h3 id="site-package-heading">
        {{ __('site_packages.card.title') }} @include('ops.dashboard._hint', ['text' => __('site_packages.card.lede')])
    </h3>
    <div class="site-package-tools">
        @if ($agreement !== null && $canPushEntitlements)
            <form method="POST" action="{{ route('ops.sites.agreement.push', $site) }}" data-ops-pending data-package-push>
                @csrf
                <button type="submit" class="ops-icon-btn" aria-label="{{ __('site_packages.card.push') }}" title="{{ __('site_packages.card.push') }}">
                    <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M8 10.5v-7m0 0L5 6.5m3-3 3 3M3 10.5v2.25h10V10.5" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
            </form>
        @endif
        @if ($hasPackage && $canManageAgreement)
            <button type="button" class="ops-icon-btn" aria-expanded="false" aria-controls="site-package-editor" aria-label="{{ __('site_packages.card.edit') }}" title="{{ __('site_packages.card.edit') }}" data-package-edit>
                <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="m10.75 3.25 2 2-7.5 7.5-2.5.5.5-2.5 7.5-7.5Z" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"/></svg>
            </button>
        @endif
    </div>
</div>

@if (! $hasPackage)
    <p class="site-package-empty">{{ __('site_packages.card.none') }}</p>
    @if ($canManageAgreement)
        <form method="POST" action="{{ route('ops.sites.agreement.store', $site) }}" class="site-operation-line" data-ops-pending data-package-form>
            @csrf
            <div class="field">
                <label class="field-label" for="package-assign">{{ __('site_packages.fields.site_package_id') }}</label>
                <select id="package-assign" class="field-input" name="site_package_id" required>
                    <option value="">{{ __('site_packages.card.choose_package') }}</option>
                    @foreach ($packageOptions as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}{{ $option->is_internal ? ' ('.__('site_packages.internal').')' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="package-assign-mode">{{ __('site_packages.fields.mode') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.mode')])</label>
                <select id="package-assign-mode" class="field-input" name="mode">
                    @foreach (SiteAgreement::MODES as $mode)
                        <option value="{{ $mode }}">{{ __('site_packages.modes.'.$mode) }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-primary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_packages.card.assign') }}</button>
        </form>
    @endif
@endif

@if ($openRequest !== null)
    <a class="site-package-request" href="{{ route('ops.site-package-requests.show', $openRequest) }}" data-package-open-request="{{ $openRequest->reference }}">
        <span><strong>{{ __('site_package_requests.card.waiting') }}</strong> <span class="muted">{{ __('site_package_requests.statuses.'.$openRequest->status) }} · {{ $openRequest->reference }}</span></span>
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="m6 3.5 4.5 4.5L6 12.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </a>
@endif

<div class="site-package-grid">
    @if ($hasPackage)
        <div class="site-package-terms">
            <div class="site-package-name">
                <strong data-package-slug="{{ $entitlements->package->slug }}">{{ $entitlements->package->name }}</strong>
                @if ($entitlements->package->is_internal)
                    <span class="status-chip">{{ __('site_packages.internal') }}</span>
                @endif
                <span class="status-chip status-{{ $agreement->isEnforced() ? 'ok' : 'unknown' }}" data-package-mode="{{ $agreement->mode }}" title="{{ __('site_packages.hints.mode') }}">{{ __('site_packages.modes.'.$agreement->mode) }}</span>
            </div>

            <dl class="site-fact-list">
                <div>
                    <dt>{{ __('site_packages.card.total') }} ({{ __('site_packages.periods.'.$agreement->period) }})</dt>
                    <dd data-package-total="{{ $pricing['total'] ?? '' }}">
                        @if ($pricing['total'] !== null)
                            <strong>{{ Money::format($pricing['total'], $pricing['currency']) }}</strong> {{ __('site_packages.card.per_'.($agreement->period === SiteAgreement::PERIOD_YEARLY ? 'year' : 'month')) }}
                            @if ($pricing['list_total'] !== null && $pricing['list_total'] !== $pricing['total'])
                                <small class="site-package-sub">{{ __('site_packages.card.list_total') }} {{ Money::format($pricing['list_total'], $pricing['currency']) }}</small>
                            @endif
                        @elseif ($pricing['currency_mismatch'])
                            {{ __('site_packages.card.currency_mismatch') }}
                        @elseif ($pricing['too_large'])
                            {{ __('site_packages.card.too_large') }}
                        @else
                            {{ __('site_packages.card.price_missing', ['list' => implode(', ', $pricing['missing'])]) }}
                        @endif
                    </dd>
                </div>
                @if ($pricing['setup'] !== null)
                    <div>
                        <dt>{{ __('site_packages.card.setup') }}</dt>
                        <dd data-package-setup="{{ $pricing['setup']['total'] ?? '' }}">
                            @if ($pricing['setup']['total'] !== null)
                                {{ Money::format($pricing['setup']['total'], $pricing['setup']['currency']) }}
                            @elseif ($pricing['setup']['missing'] !== [])
                                {{ __('site_packages.card.setup_missing', ['list' => implode(', ', $pricing['setup']['missing'])]) }}
                            @else
                                {{ __('site_packages.card.'.($pricing['setup']['currency'] === null ? 'currency_mismatch' : 'too_large')) }}
                            @endif
                        </dd>
                    </div>
                @endif
                @if ($agreement->discount_type !== SiteAgreement::DISCOUNT_NONE)
                    <div>
                        <dt>{{ __('site_packages.card.discount') }}</dt>
                        <dd>
                            {{ $agreement->discount_type === SiteAgreement::DISCOUNT_PERCENT ? '%'.rtrim(rtrim(str_replace('.', ',', (string) $agreement->discount_value), '0'), ',') : Money::format($agreement->discount_value, $pricing['currency'] ?? $entitlements->package->currency) }}
                            @if ($agreement->discount_type === SiteAgreement::DISCOUNT_PERCENT && $pricing['discount'] !== null)
                                <small class="site-package-sub">{{ Money::format($pricing['discount'], $pricing['currency']) }}</small>
                            @endif
                        </dd>
                    </div>
                @endif
                @if ($agreement->starts_at !== null || $agreement->ends_at !== null)
                    <div>
                        <dt>{{ __('site_packages.card.dates') }}</dt>
                        <dd>
                            @if ($agreement->starts_at !== null && $agreement->ends_at !== null)
                                {{ __('site_packages.card.dates_range', ['start' => $date($agreement->starts_at), 'end' => $date($agreement->ends_at)]) }}
                            @elseif ($agreement->starts_at !== null)
                                {{ __('site_packages.card.dates_open', ['start' => $date($agreement->starts_at)]) }}
                            @else
                                {{ __('site_packages.card.dates_end', ['end' => $date($agreement->ends_at)]) }}
                            @endif
                            @if ($ended)
                                <span class="status-chip status-unknown" title="{{ __('site_packages.hints.ends_at') }}">{{ __('site_packages.card.ended') }}</span>
                            @endif
                        </dd>
                    </div>
                @endif
                @if ($agreement->addons->isNotEmpty())
                    <div>
                        <dt>{{ __('site_packages.card.addons') }}</dt>
                        <dd>
                            <ul class="site-package-addons">
                                @foreach ($agreement->addons->sortBy('addon.sort') as $row)
                                    <li data-package-addon="{{ $row->addon->slug }}">{{ $row->addon->name }} <span>{{ __('site_packages.card.quantity_value', ['count' => $row->quantity]) }}</span></li>
                                @endforeach
                            </ul>
                        </dd>
                    </div>
                @endif
                <div>
                    <dt>{{ __('site_packages.card.push_state') }}</dt>
                    <dd>
                        <span class="status-chip status-{{ $pushClass }}" data-package-push-state="{{ $pushState }}">{{ __('site_packages.push_states.'.$pushState) }}</span>
                        @if ($pushState === SiteAgreement::PUSH_IN_SYNC && $agreement->pushed_at !== null)
                            <small class="site-package-sub">{{ $agreement->pushed_at->diffForHumans() }}</small>
                        @endif
                    </dd>
                </div>
                @if (filled($agreement->note))
                    <div><dt>{{ __('site_packages.fields.note') }}</dt><dd class="site-package-note">{{ $agreement->note }}</dd></div>
                @endif
            </dl>
        </div>
    @endif

    <div class="site-package-usage" aria-labelledby="site-package-usage-heading" role="group">
        <div class="site-package-usage-head">
            <h4 id="site-package-usage-heading">{{ __('site_packages.card.usage') }}</h4>
            @if ($hasUsage && $site->last_health_at !== null)
                <small>{{ __('site_packages.card.usage_at', ['time' => $site->last_health_at->diffForHumans()]) }}</small>
            @endif
        </div>
        @if (! $hasUsage)
            <p class="site-package-empty">{{ __('site_packages.card.usage_none') }}</p>
        @endif
        @if ($hasUsage || $hasPackage)
            <ul class="site-package-meters">
                @foreach ($usageRows as $row)
                    @php
                        $used = $row['used'] === null ? ($hasUsage ? __('site_packages.card.usage_unknown') : null) : SiteLimits::format($row['key'], $row['used']);
                        $limit = ! $hasPackage ? null : ($row['unlimited'] ? __('site_packages.card.usage_unlimited') : SiteLimits::format($row['key'], $row['limit']));
                    @endphp
                    <li class="site-package-meter is-{{ $row['state'] }}" data-usage="{{ $row['key'] }}" data-usage-state="{{ $row['state'] }}">
                        <span class="site-package-meter-label">{{ $row['label'] }}</span>
                        <span class="site-package-meter-value">
                            @if ($row['state'] === 'over')
                                <span class="visually-hidden">{{ __('site_packages.card.usage_over') }}:</span>
                            @endif
                            {{ implode(' / ', array_filter([$used, $limit], static fn ($part): bool => $part !== null)) }}
                        </span>
                        @if ($row['limit'] !== null && $row['used'] !== null)
                            <span class="site-package-bar" aria-hidden="true"><span style="width: {{ $row['state'] === 'over' ? 100 : min(100, (int) $row['percent']) }}%"></span></span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>

@if ($hasPackage && $missingRequirements !== [])
    <p class="ops-alert ops-alert-warning" role="status" data-package-missing>
        {{ __('site_packages.requires_warning', ['list' => collect($missingRequirements)->map(fn ($neededBy, $slug) => __('site_packages.requires_item', ['missing' => ModuleCatalog::name($slug), 'needed_by' => ModuleCatalog::names($neededBy)]))->implode(', ')]) }}
    </p>
@endif
@if ($agreement !== null && $pushErrorLabel !== null)
    <p class="ops-alert ops-alert-warning" role="status" data-package-push-error>{{ $pushErrorLabel }}</p>
@endif

@if ($hasPackage && $canManageAgreement)
    <div id="site-package-editor" class="site-package-editor" data-package-editor hidden>
        <form method="POST" action="{{ route('ops.sites.agreement.store', $site) }}" class="site-package-form" data-ops-pending data-package-form>
            @csrf
            <div class="field">
                <label class="field-label" for="agreement-package">{{ __('site_packages.fields.site_package_id') }}</label>
                <select id="agreement-package" class="field-input" name="site_package_id" required>
                    @foreach ($packageOptions as $option)
                        <option value="{{ $option->id }}" @selected($option->id === $agreement->site_package_id)>{{ $option->name }}{{ $option->is_internal ? ' ('.__('site_packages.internal').')' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="agreement-mode">{{ __('site_packages.fields.mode') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.mode')])</label>
                <select id="agreement-mode" class="field-input" name="mode">
                    @foreach (SiteAgreement::MODES as $mode)
                        <option value="{{ $mode }}" @selected($mode === $agreement->mode)>{{ __('site_packages.modes.'.$mode) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="agreement-period">{{ __('site_packages.fields.period') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.period')])</label>
                <select id="agreement-period" class="field-input" name="period">
                    @foreach (SiteAgreement::PERIODS as $period)
                        <option value="{{ $period }}" @selected($period === $agreement->period)>{{ __('site_packages.periods.'.$period) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="field-label" for="agreement-price">{{ __('site_packages.fields.package_price') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.package_price')])</label>
                <input id="agreement-price" class="field-input" type="number" name="package_price" step="0.01" min="0" max="{{ Money::MAX_AMOUNT }}" inputmode="decimal" value="{{ $agreement->package_price }}" placeholder="{{ Money::format($entitlements->package->priceFor($agreement->period), $entitlements->package->currency) ?? __('site_packages.no_price') }}">
            </div>
            <div class="field">
                <label class="field-label" for="agreement-discount-type">{{ __('site_packages.fields.discount_type') }}</label>
                <select id="agreement-discount-type" class="field-input" name="discount_type" data-package-discount-type>
                    @foreach (SiteAgreement::DISCOUNTS as $discount)
                        <option value="{{ $discount }}" @selected($discount === $agreement->discount_type)>{{ __('site_packages.discounts.'.$discount) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field" data-package-discount-value @if ($agreement->discount_type === SiteAgreement::DISCOUNT_NONE) hidden @endif>
                <label class="field-label" for="agreement-discount-value">{{ __('site_packages.fields.discount_value') }}</label>
                <input id="agreement-discount-value" class="field-input" type="number" name="discount_value" step="0.01" min="0" max="{{ Money::MAX_AMOUNT }}" inputmode="decimal" value="{{ $agreement->discount_value }}">
            </div>
            <div class="field">
                <label class="field-label" for="agreement-starts">{{ __('site_packages.fields.starts_at') }}</label>
                <input id="agreement-starts" class="field-input" type="date" name="starts_at" value="{{ $agreement->starts_at?->toDateString() }}">
            </div>
            <div class="field">
                <label class="field-label" for="agreement-ends">{{ __('site_packages.fields.ends_at') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.ends_at')])</label>
                <input id="agreement-ends" class="field-input" type="date" name="ends_at" value="{{ $agreement->ends_at?->toDateString() }}">
            </div>
            <div class="field is-wide">
                <label class="field-label" for="agreement-note">{{ __('site_packages.fields.note') }} @include('ops.dashboard._hint', ['text' => __('site_packages.hints.note')])</label>
                <textarea id="agreement-note" class="field-input field-textarea" name="note" rows="2" maxlength="2000">{{ $agreement->note }}</textarea>
            </div>
            <div class="form-actions is-wide">
                <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.saving') }}">{{ __('ops.actions.save') }}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-package-edit-close>{{ __('ops.actions.cancel') }}</button>
            </div>
        </form>

        <section class="site-package-addon-editor" aria-labelledby="site-package-addons-heading">
            <h4 id="site-package-addons-heading">{{ __('site_packages.card.addons') }}</h4>
            @if ($agreement->addons->isEmpty())
                <p class="site-package-empty">{{ __('site_packages.card.addons_none') }}</p>
            @endif
            @foreach ($agreement->addons->sortBy('addon.sort') as $row)
                @php $hasSetup = $row->addon->price_setup !== null || $row->setup_price !== null; @endphp
                <div @class(['site-package-addon-row', 'has-setup' => $hasSetup])>
                    <form method="POST" action="{{ route('ops.sites.agreement.addons.store', [$site, $row->addon]) }}" data-ops-pending data-package-form data-package-keep-open>
                        @csrf
                        <span class="site-package-addon-name">{{ $row->addon->name }}</span>
                        <div class="field">
                            <label class="field-label" for="addon-qty-{{ $row->addon->slug }}">{{ __('site_packages.fields.quantity') }}</label>
                            <input id="addon-qty-{{ $row->addon->slug }}" class="field-input" type="number" name="quantity" min="1" max="{{ $row->addon->exclusive_group === null ? 10000 : 1 }}" value="{{ $row->quantity }}" required @readonly($row->addon->exclusive_group !== null)>
                        </div>
                        <div class="field">
                            <label class="field-label" for="addon-price-{{ $row->addon->slug }}">{{ __('site_packages.fields.unit_price') }}</label>
                            <input id="addon-price-{{ $row->addon->slug }}" class="field-input" type="number" name="unit_price" step="0.01" min="0" max="{{ Money::MAX_AMOUNT }}" inputmode="decimal" value="{{ $row->unit_price }}" placeholder="{{ Money::format($row->addon->priceFor($agreement->period), $row->addon->currency) ?? __('site_packages.no_price') }}">
                        </div>
                        @if ($hasSetup)
                            <div class="field">
                                <label class="field-label" for="addon-setup-{{ $row->addon->slug }}">{{ __('site_packages.fields.setup_price') }}</label>
                                <input id="addon-setup-{{ $row->addon->slug }}" class="field-input" type="number" name="setup_price" step="0.01" min="0" max="{{ Money::MAX_AMOUNT }}" inputmode="decimal" value="{{ $row->setup_price }}" placeholder="{{ Money::setup($row->addon->price_setup, $row->addon->price_setup_from, $row->addon->currency) ?? __('site_packages.no_price') }}">
                            </div>
                        @endif
                        <button type="submit" class="ops-icon-btn is-lg" aria-label="{{ __('site_packages.card.save_addon', ['name' => $row->addon->name]) }}" title="{{ __('site_packages.card.save_addon', ['name' => $row->addon->name]) }}">
                            <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="m3.5 8.5 3 3 6-7" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </form>
                    <form method="POST" action="{{ route('ops.sites.agreement.addons.destroy', [$site, $row->addon]) }}" data-package-form data-package-keep-open data-confirm="{{ __('site_packages.card.remove_addon_confirm', ['name' => $row->addon->name]) }}" data-confirm-title="{{ __('site_packages.card.remove_addon_title') }}" data-confirm-label="{{ __('ops.actions.delete') }}" data-confirm-danger="true">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="ops-icon-btn is-lg" aria-label="{{ __('site_packages.card.remove_addon', ['name' => $row->addon->name]) }}" title="{{ __('site_packages.card.remove_addon', ['name' => $row->addon->name]) }}">
                            <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5l.5 8.5h6l.5-8.5" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </form>
                </div>
            @endforeach

            @php [$taken, $free] = $addonOptions->partition(fn ($option): bool => isset($takenGroups[$option->exclusive_group ?? ''])); @endphp
            @if ($free->isNotEmpty())
                {{-- The select names the add-on; sites-package.js puts it into the action. --}}
                <form method="POST" action="{{ route('ops.sites.agreement.addons.store', [$site, $free->first()]) }}" class="site-operation-line" data-ops-pending data-package-form data-package-keep-open data-package-addon-add>
                    @csrf
                    <div class="field">
                        <label class="field-label" for="addon-new">{{ __('site_packages.card.addon_select') }}</label>
                        <select id="addon-new" class="field-input" data-package-addon-select>
                            @foreach ($free as $option)
                                <option value="{{ route('ops.sites.agreement.addons.store', [$site, $option]) }}">{{ $option->name }}</option>
                            @endforeach
                            @foreach ($taken as $option)
                                <option disabled>{{ __('site_packages.card.addon_taken', ['name' => $option->name, 'taken' => $takenGroups[$option->exclusive_group]]) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field site-package-qty">
                        <label class="field-label" for="addon-new-qty">{{ __('site_packages.fields.quantity') }}</label>
                        <input id="addon-new-qty" class="field-input" type="number" name="quantity" min="1" max="10000" value="1" required>
                    </div>
                    <button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_packages.card.add_addon') }}</button>
                </form>
            @endif
        </section>

        <form method="POST" action="{{ route('ops.sites.agreement.destroy', $site) }}" class="site-package-remove" data-package-form data-confirm="{{ __('site_packages.card.remove_confirm', ['name' => $site->name]) }}" data-confirm-title="{{ __('site_packages.card.remove_title') }}" data-confirm-label="{{ __('site_packages.card.remove') }}" data-confirm-danger="true">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm">{{ __('site_packages.card.remove') }}</button>
        </form>
    </div>
@endif
