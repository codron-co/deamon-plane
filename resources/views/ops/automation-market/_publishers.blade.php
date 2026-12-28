@if ($sites->isEmpty())
    <div class="empty-panel empty-panel-filtered">
        <h2>{{ __('automation_market.publishers.empty') }}</h2>
        @if ($filtersActive)
            <div class="empty-panel-actions">
                <a class="btn btn-primary" href="{{ route('ops.automation-market.publishers') }}">{{ __('ops.actions.clear_filters') }}</a>
            </div>
        @endif
    </div>
@else
    <div class="sites-table-wrap market-publishers">
        <table class="ops-table market-table">
            <thead>
                <tr>
                    <th>{{ __('automation_market.fields.site') }}</th>
                    <th class="ops-num-col">{{ __('automation_market.publishers.listings') }}</th>
                    <th>{{ __('automation_market.columns.status') }}</th>
                    <th>{{ __('automation_market.publishers.address') }}</th>
                    <th><span class="visually-hidden">{{ __('automation_market.publishers.actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sites as $site)
                    @php
                        $state = $states->get($site->id);
                        $official = $state?->is_official === true;
                        $blocked = $state?->isBlocked() === true;
                    @endphp
                    <tr data-market-publisher="{{ $site->slug }}">
                        <td class="market-name">
                            <a class="site-name" href="{{ route('ops.sites.show', $site) }}">{{ $site->name }}</a>
                            <span class="muted">{{ $site->primary_domain ?? $site->slug }}</span>
                        </td>
                        <td @class(['ops-num-col', 'is-blank' => (int) $site->market_listings_all === 0]) data-label="{{ __('automation_market.publishers.listings') }}">
                            @if ((int) $site->market_listings_all > 0)
                                <a href="{{ route('ops.automation-market.index', ['q' => $site->name]) }}">{{ $site->market_listings }}</a>
                            @else
                                <span class="muted">0</span>
                            @endif
                        </td>
                        <td @class(['is-plain', 'is-blank' => ! $official && ! $blocked]) data-label="{{ __('automation_market.columns.status') }}">
                            @if ($official)
                                <span class="status-chip status-active">{{ __('automation_market.publishers.official') }}</span>
                            @endif
                            @if ($blocked)
                                <span class="status-chip status-failed" title="{{ $state->publish_block_reason }}">{{ __('automation_market.publishers.blocked') }}</span>
                            @endif
                            @if (! $official && ! $blocked)
                                <span class="muted">{{ __('automation_market.publishers.ordinary') }}</span>
                            @endif
                        </td>
                        <td @class(['muted', 'is-blank' => $state?->configure_error === null && $state?->configured_at !== null]) data-label="{{ __('automation_market.publishers.address') }}">
                            @if ($state?->configure_error === 'unsupported')
                                {{ __('automation_market.publishers.unsupported') }}
                            @elseif ($state?->configure_error !== null)
                                <span class="market-alert">{{ __('automation_market.publishers.failed', ['error' => $state->configure_error]) }}</span>
                            @elseif ($state?->configured_at !== null)
                                {{ __('automation_market.publishers.configured') }}
                            @else
                                {{ __('automation_market.publishers.pending') }}
                            @endif
                        </td>
                        <td class="ops-row-actions">
                            @if ($canReview || $canSetOfficial)
                                <details class="ops-action-menu ops-action-menu-compact" data-ops-action-menu>
                                    <summary class="btn btn-ghost btn-sm" aria-label="{{ __('automation_market.publishers.actions_for', ['site' => $site->name]) }}" title="{{ __('automation_market.publishers.actions') }}">
                                        <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><circle cx="3.5" cy="8" r="1.25" fill="currentColor"/><circle cx="8" cy="8" r="1.25" fill="currentColor"/><circle cx="12.5" cy="8" r="1.25" fill="currentColor"/></svg>
                                    </summary>
                                    <div class="ops-action-popover ops-action-popover-form market-popover">
                                        @if ($canSetOfficial)
                                            <form method="POST" action="{{ route('ops.automation-market.publishers.official', $site) }}" data-ops-pending data-ops-list-refresh
                                                data-confirm="{{ __('automation_market.publishers.'.($official ? 'official_off_confirm' : 'official_on_confirm'), ['site' => $site->name]) }}"
                                                data-confirm-title="{{ __('automation_market.publishers.'.($official ? 'official_off' : 'official_on')) }}"
                                                data-confirm-label="{{ __('automation_market.publishers.'.($official ? 'official_off' : 'official_on')) }}"
                                                data-confirm-danger="{{ $official ? 'true' : 'false' }}">
                                                @csrf
                                                <input type="hidden" name="official" value="{{ $official ? 0 : 1 }}">
                                                <button type="submit" class="ops-menu-button" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.publishers.'.($official ? 'official_off' : 'official_on')) }}</button>
                                            </form>
                                        @endif
                                        @if ($canReview && $blocked)
                                            <form method="POST" action="{{ route('ops.automation-market.publishers.unblock', $site) }}" data-ops-pending data-ops-list-refresh
                                                data-confirm="{{ __('automation_market.publishers.unblock_confirm', ['site' => $site->name]) }}"
                                                data-confirm-title="{{ __('automation_market.publishers.unblock') }}" data-confirm-label="{{ __('automation_market.publishers.unblock') }}" data-confirm-danger="false">
                                                @csrf
                                                <button type="submit" class="ops-menu-button" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.publishers.unblock') }}</button>
                                            </form>
                                        @elseif ($canReview)
                                            @if ($canSetOfficial)
                                                <div class="ops-action-sep" role="separator"></div>
                                            @endif
                                            <form method="POST" action="{{ route('ops.automation-market.publishers.block', $site) }}" class="ops-form" data-ops-pending data-ops-list-refresh>
                                                @csrf
                                                <div class="field">
                                                    <label class="field-label" for="market_block_{{ $site->id }}">{{ __('automation_market.publishers.block_reason') }}</label>
                                                    <textarea id="market_block_{{ $site->id }}" class="field-input" name="reason" rows="2" required minlength="5" maxlength="300"></textarea>
                                                </div>
                                                <label class="market-check"><input type="checkbox" name="hide_listings" value="1"> <span>{{ __('automation_market.publishers.hide_listings') }}</span></label>
                                                <button type="submit" class="btn btn-danger btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.publishers.block') }}</button>
                                            </form>
                                        @endif
                                    </div>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @include('ops.partials.pagination', ['paginator' => $sites, 'label' => __('automation_market.pagination')])
@endif
