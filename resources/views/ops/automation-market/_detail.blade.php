@php
    /** @var \App\Models\AutomationMarketListing $listing */
    $current = $shown->version === $listing->version;
    $status = $listing->status();
    $badge = $listing->badge();
    $openReports = $listing->reports->filter->isOpen();
@endphp

<header class="market-head">
    <div class="market-head-copy">
        <div class="market-chips">
            @include('ops.automation-market._badge', ['badge' => $badge])
            @if ($status !== 'published')
                <span class="status-chip {{ $status === 'hidden' ? 'status-failed' : '' }}" data-market-status="{{ $status }}">{{ __('automation_market.statuses.'.$status) }}</span>
            @endif
        </div>
        <p class="market-summary">{{ $shown->summary }}</p>
    </div>
    @if ($canReview)
        <div class="market-actions">
            @if ($status === 'hidden')
                @if ($current)
                    <form method="POST" action="{{ route('ops.automation-market.unhide', $listing) }}" data-ops-pending data-ops-list-refresh
                        data-confirm="{{ __('automation_market.actions.unhide_confirm', ['name' => $listing->name, 'version' => $shown->version]) }}"
                        data-confirm-title="{{ __('automation_market.actions.unhide') }}" data-confirm-label="{{ __('automation_market.actions.unhide') }}" data-confirm-danger="false">
                        @csrf
                        <input type="hidden" name="version" value="{{ $shown->version }}">
                        <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.actions.unhide') }}</button>
                    </form>
                @endif
            @else
                <details class="ops-action-menu" data-ops-action-menu>
                    <summary class="btn btn-ghost btn-sm">{{ __('automation_market.actions.hide') }}</summary>
                    <div class="ops-action-popover ops-action-popover-form market-popover">
                        <form method="POST" action="{{ route('ops.automation-market.hide', $listing) }}" class="ops-form" data-ops-pending data-ops-list-refresh>
                            @csrf
                            <div class="field">
                                <label class="field-label" for="market_hide_reason">{{ __('automation_market.actions.reason') }}</label>
                                <textarea id="market_hide_reason" class="field-input" name="reason" rows="3" required minlength="5" maxlength="300"></textarea>
                                <p class="field-hint">{{ __('automation_market.actions.hide_hint') }}</p>
                            </div>
                            <button type="submit" class="btn btn-danger btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.actions.hide') }}</button>
                        </form>
                    </div>
                </details>
            @endif
            @if ($badge === 'verified')
                <form method="POST" action="{{ route('ops.automation-market.unverify', $listing) }}" data-ops-pending data-ops-list-refresh
                    data-confirm="{{ __('automation_market.actions.unverify_confirm', ['name' => $listing->name]) }}"
                    data-confirm-title="{{ __('automation_market.actions.unverify') }}" data-confirm-label="{{ __('automation_market.actions.unverify') }}" data-confirm-danger="true">
                    @csrf
                    <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.actions.unverify') }}</button>
                </form>
            @endif
            @if ($badge === 'community' && $current && $status === 'published')
                <form method="POST" action="{{ route('ops.automation-market.verify', $listing) }}" data-ops-pending data-ops-list-refresh
                    data-confirm="{{ __('automation_market.actions.verify_confirm', ['name' => $listing->name, 'version' => $shown->version]) }}"
                    data-confirm-title="{{ __('automation_market.actions.verify') }}" data-confirm-label="{{ __('automation_market.actions.verify') }}" data-confirm-danger="false">
                    @csrf
                    <input type="hidden" name="version" value="{{ $shown->version }}">
                    <button type="submit" class="btn btn-primary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.actions.verify_version', ['version' => $shown->version]) }}</button>
                </form>
            @endif
        </div>
    @endif
</header>

@if ($status === 'hidden')
    <p class="market-note is-danger">{{ __('automation_market.notes.hidden', ['reason' => $listing->hidden_reason, 'by' => $listing->hider?->name ?? __('ops.activity.system')]) }}</p>
@endif
@if (! $current)
    <p class="market-note">{{ __('automation_market.notes.old_version', ['version' => $shown->version, 'current' => $listing->version]) }}
        <a href="{{ route('ops.automation-market.show', $listing) }}">{{ __('automation_market.notes.open_current') }}</a></p>
@elseif ($badge === 'community' && $listing->verified_version !== null)
    <p class="market-note">{{ __('automation_market.notes.changed_since', ['version' => $listing->verified_version]) }}</p>
@endif

@if ($content['damaged'])
    <p class="market-note is-danger">{{ __('automation_market.notes.damaged') }}</p>
@endif

<div class="site-overview-grid market-grid">
    <div class="market-main">
        <article class="site-card" aria-labelledby="market-steps">
            <div class="site-card-head"><h3 id="market-steps">{{ __('automation_market.sections.steps') }}</h3></div>
            <ol class="market-steps">
                @foreach ($content['steps'] as $step)
                    <li>
                        <span class="market-step-number" aria-hidden="true">{{ $step['number'] }}</span>
                        <div>
                            <p class="market-step-title"><strong>{{ $step['title'] }}</strong> @if ($step['label'] !== '')<span class="muted">{{ $step['label'] }}</span>@endif</p>
                            @foreach ($step['detail'] as $line)
                                <p class="market-text">{{ $line }}</p>
                            @endforeach
                            @foreach ($step['warnings'] as $warning)
                                <p class="market-text market-alert">{{ $warning }}</p>
                            @endforeach
                            @foreach ($step['next'] as $next)
                                @if ($next['branch'] !== '' || $next['number'] !== $step['number'] + 1)
                                    <p class="market-step-next muted">{{ __('automation_market.next', ['branch' => $next['branch'] === '' ? __('automation_market.branches.then') : __('automation_market.branches.'.$next['branch']), 'number' => $next['number']]) }}</p>
                                @endif
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ol>
        </article>

        <article class="site-card" aria-labelledby="market-effects">
            <div class="site-card-head"><h3 id="market-effects">{{ __('automation_market.sections.effects') }}</h3></div>
            @if ($content['effects'] === [])
                <p class="muted">{{ __('automation_market.sections.no_effects') }}</p>
            @else
                <dl class="site-fact-list">
                    @foreach ($content['effects'] as $effect)
                        <div>
                            <dt>{{ __('automation_market.step', ['number' => $effect['number']]) }}</dt>
                            <dd>
                                <span class="{{ $effect['kind'] === 'unknown' ? 'market-alert' : '' }}">{{ __('automation_market.kinds.'.$effect['kind'], ['title' => $effect['title']]) }}</span>
                                @foreach ($effect['targets'] as $target)
                                    <span class="market-text">{{ $target['field'] }}: {{ $target['value'] }}</span>
                                @endforeach
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @endif
            <h4>{{ __('automation_market.sections.reads') }}</h4>
            @if ($content['reads'] === [])
                <p class="muted">{{ __('automation_market.sections.no_reads') }}</p>
            @else
                <ul class="market-reads">
                    @foreach ($content['reads'] as $read)
                        <li><code>{{ $read['path'] }}</code> <span class="muted">{{ __('automation_market.in_steps', ['steps' => implode(', ', $read['steps'])]) }}</span></li>
                    @endforeach
                </ul>
            @endif
        </article>

        <article class="site-card" aria-labelledby="market-texts">
            <details class="settings-fold">
            <summary><h3 id="market-texts">{{ __('automation_market.sections.texts') }}</h3><span class="site-disclosure-icon" aria-hidden="true"></span></summary>
            <dl class="site-fact-list market-texts">
                <div><dt>{{ __('automation_market.fields.name') }}</dt><dd class="market-text">{{ $shown->name }}</dd></div>
                <div><dt>{{ __('automation_market.fields.publisher') }}</dt><dd class="market-text">{{ $shown->publisher }}</dd></div>
                <div><dt>{{ __('automation_market.fields.summary') }}</dt><dd class="market-text">{{ $shown->summary }}</dd></div>
                <div><dt>{{ __('automation_market.fields.description') }}</dt><dd class="market-text">{{ $shown->description !== '' ? $shown->description : __('ops.none') }}</dd></div>
                @foreach ($content['texts'] as $text)
                    <div><dt>{{ __('automation_market.step', ['number' => $text['number']]) }}<br><code>{{ $text['field'] }}</code></dt><dd class="market-text">{{ $text['value'] }}</dd></div>
                @endforeach
            </dl>
            </details>
        </article>
    </div>

    <div class="market-side">
        <article class="site-card" aria-labelledby="market-reports">
            <div class="site-card-head"><h3 id="market-reports">{{ __('automation_market.sections.reports') }} @if ($openReports->isNotEmpty())<span class="market-alert">{{ $openReports->count() }}</span>@endif</h3></div>
            @forelse ($listing->reports as $report)
                <div class="market-report {{ $report->isOpen() ? '' : 'is-closed' }}">
                    <div>
                        <p><strong>{{ __('automation_market.reasons.'.$report->reason) }}</strong></p>
                        @if (filled($report->note))
                            <p class="market-text">{{ $report->note }}</p>
                        @endif
                        <p class="muted">{{ $report->site?->name ?? __('automation_market.site_deleted') }}, v{{ $report->version }}, {{ $report->created_at?->format('d.m.Y H:i') }}@unless ($report->isOpen()), {{ __('automation_market.report_closed_by', ['name' => $report->closer?->name ?? __('ops.none')]) }}@endunless</p>
                    </div>
                    @if ($report->isOpen() && $canReview)
                        <form method="POST" action="{{ route('ops.automation-market.reports.close', [$listing, $report->id]) }}" data-ops-pending data-ops-list-refresh>
                            @csrf
                            <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('automation_market.actions.close_report') }}</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="muted">{{ __('automation_market.sections.no_reports') }}</p>
            @endforelse
        </article>

        <article class="site-card" aria-labelledby="market-facts">
            <div class="site-card-head"><h3 id="market-facts">{{ __('automation_market.sections.facts') }}</h3></div>
            <dl class="site-fact-list">
                <div>
                    <dt>{{ __('automation_market.fields.site') }}</dt>
                    <dd>
                        @if ($listing->site && ! $listing->site->trashed())
                            <a href="{{ route('ops.sites.show', $listing->site) }}">{{ $listing->site->name }}</a>
                            <a class="market-fact-link" href="{{ route('ops.automation-market.publishers', ['q' => $listing->site->slug]) }}">{{ __('automation_market.publisher_settings') }}</a>
                        @else
                            {{ $listing->site?->name ?? __('automation_market.site_deleted') }}
                        @endif
                        @if ($listing->marketSite?->isBlocked())
                            <span class="market-alert">{{ __('automation_market.publishers.blocked') }}</span>
                        @endif
                    </dd>
                </div>
                <div><dt>{{ __('automation_market.fields.category') }}</dt><dd>{{ __('automation_market.categories.'.$shown->category) }}</dd></div>
                <div><dt>{{ __('automation_market.fields.trigger') }}</dt><dd>{{ $triggerLabel }}</dd></div>
                <div><dt>{{ __('automation_market.fields.modules') }}</dt><dd>{{ implode(', ', array_filter((array) $shown->modules, is_string(...))) ?: __('ops.none') }}</dd></div>
                <div><dt>{{ __('automation_market.fields.cms_version') }}</dt><dd>{{ $shown->cms_version }}</dd></div>
                <div><dt>{{ __('automation_market.fields.installs') }}</dt><dd>{{ $listing->installs }}</dd></div>
                <div><dt>{{ __('automation_market.fields.published') }}</dt><dd>{{ $listing->published_at->format('d.m.Y H:i') }}</dd></div>
                @if ($listing->verified_version !== null)
                    <div><dt>{{ __('automation_market.fields.verified') }}</dt><dd>{{ __('automation_market.verified_by', ['version' => $listing->verified_version, 'name' => $listing->verifier?->name ?? __('ops.none'), 'at' => $listing->verified_at?->format('d.m.Y H:i')]) }}</dd></div>
                @endif
            </dl>
        </article>

        <article class="site-card" aria-labelledby="market-versions">
            <div class="site-card-head"><h3 id="market-versions">{{ __('automation_market.sections.versions') }}</h3></div>
            <ul class="market-versions">
                @foreach ($versions as $version)
                    <li>
                        <a href="{{ route('ops.automation-market.show', ['listing' => $listing, ...($version->version === $listing->version ? [] : ['version' => $version->version])]) }}" @if ($version->version === $shown->version) aria-current="true" @endif>v{{ $version->version }}</a>
                        <span class="muted">{{ $version->created_at->format('d.m.Y H:i') }}</span>
                        @if ($version->version === $listing->verified_version)
                            <span class="muted">{{ __('automation_market.version_verified') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </article>
    </div>
</div>
