@php
    /** @var \App\Models\Site $site */
    $canEditScraper = $canEdit ?? false;
    $canManageScraperCredits = auth()->user()?->can('manageScraperCredits', $site) ?? false;
    /** @var \App\Models\ScraperWallet|null $scraperWallet */
    $scraperWallet = $site->scraperWallet;
    $scraperPackage = $scraperWallet?->package ?? \App\Services\Scraper\ScraperPackages::FREE;
    $scraperFreeCredits = $scraperWallet?->free_credits_left ?? \App\Services\Scraper\ScraperPackages::freeCredits();
    $scraperFreePlaces = $scraperWallet?->free_places_left ?? \App\Services\Scraper\ScraperPackages::freePlaces();
    $scraperPackageCredits = $scraperWallet?->package_credits_left ?? 0;
    $scraperPacks = $scraperWallet?->activePacksQuery()->get() ?? collect();
    $scraperPackCredits = (int) $scraperPacks->sum('credits_left');
    $scraperTotal = $scraperFreeCredits + $scraperPackageCredits + $scraperPackCredits;
    $scraperPushState = $scraperWallet?->pushState() ?? 'never';
    $scraperPushError = (string) ($scraperWallet?->settings_push_error ?? '');
    $scraperPushErrorKey = str_starts_with($scraperPushError, 'http_') ? 'http_error' : $scraperPushError;
    $scraperEntries = $scraperWallet?->entries()->orderByDesc('id')->limit(10)->get() ?? collect();
    $scraperActorIds = $scraperEntries->map(fn ($entry) => str_starts_with((string) $entry->actor, 'user:') ? (int) substr((string) $entry->actor, 5) : null)->filter()->unique()->values();
    $scraperActors = $scraperActorIds->isEmpty() ? collect() : \App\Models\User::query()->whereIn('id', $scraperActorIds)->pluck('name', 'id');
    $fmt = static fn (int $value): string => number_format($value, 0, ',', '.');
@endphp

<article id="site-scraper" class="site-card site-operation" aria-labelledby="site-scraper-heading">
    <div class="site-card-head">
        <h3 id="site-scraper-heading">
            {{ __('scraper.title') }} @include('ops.dashboard._hint', ['text' => __('scraper.lede')])
            <span class="status-chip" data-scraper-package="{{ $scraperPackage }}">{{ __('scraper.packages.'.$scraperPackage) }}</span>
        </h3>
        @if ($canEditScraper)
            <div class="form-actions">
                <form method="POST" action="{{ route('ops.sites.scraper.push', $site) }}" data-ops-pending data-reload-on-success>@csrf<button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('scraper.actions.push') }}</button></form>
            </div>
        @endif
    </div>

    <dl class="site-fact-list is-compact">
        <div><dt>{{ __('scraper.facts.total') }}</dt><dd data-scraper-total="{{ $scraperTotal }}"><strong>{{ $fmt($scraperTotal) }}</strong></dd></div>
        <div><dt>{{ __('scraper.facts.free') }}</dt><dd>{{ __('scraper.free_value', ['credits' => $fmt($scraperFreeCredits), 'places' => $fmt($scraperFreePlaces)]) }}</dd></div>
        <div><dt>{{ __('scraper.facts.package_credits') }}</dt><dd>{{ $fmt($scraperPackageCredits) }}</dd></div>
        @if ($scraperPackCredits > 0)
            <div><dt>{{ __('scraper.facts.packs') }}</dt><dd>{{ __('scraper.packs_value', ['credits' => $fmt($scraperPackCredits), 'date' => $scraperPacks->first()?->expires_at?->format('Y-m-d')]) }}</dd></div>
        @endif
        @if ($scraperWallet?->period_start && $scraperWallet?->period_end)
            <div><dt>{{ __('scraper.facts.period') }}</dt><dd>{{ __('scraper.period_value', ['start' => $scraperWallet->period_start->format('Y-m-d'), 'end' => $scraperWallet->period_end->format('Y-m-d')]) }}</dd></div>
        @endif
        <div>
            <dt>{{ __('scraper.facts.push') }}</dt>
            <dd><span class="status-chip status-{{ $scraperPushState === 'ok' ? 'ok' : ($scraperPushState === 'failed' ? 'error' : 'unknown') }}" data-scraper-push="{{ $scraperPushState }}">{{ __('scraper.push_states.'.$scraperPushState) }}</span></dd>
        </div>
    </dl>

    @if ($scraperPushState === 'failed' && $scraperPushError !== '')
        <p class="ops-alert ops-alert-warning" role="status" data-scraper-push-error>
            {{ \Illuminate\Support\Facades\Lang::has('scraper.push_errors.'.$scraperPushErrorKey) ? __('scraper.push_errors.'.$scraperPushErrorKey) : $scraperPushError }}
        </p>
    @endif

    @if ($canManageScraperCredits)
        <form method="POST" action="{{ route('ops.sites.scraper.package', $site) }}" class="ops-form" data-ops-pending data-reload-on-success>
            @csrf
            <div class="site-operation-line">
                <div class="field">
                    <label class="field-label" for="site_scraper_package">{{ __('scraper.fields.package') }}</label>
                    <select id="site_scraper_package" class="field-input" name="package">
                        @foreach (\App\Services\Scraper\ScraperPackages::slugs() as $slug)
                            <option value="{{ $slug }}" @selected($scraperPackage === $slug)>
                                {{ $slug === \App\Services\Scraper\ScraperPackages::FREE
                                    ? __('scraper.package_option_free', ['name' => __('scraper.packages.'.$slug)])
                                    : __('scraper.package_option', ['name' => __('scraper.packages.'.$slug), 'credits' => $fmt(\App\Services\Scraper\ScraperPackages::credits($slug)), 'price' => $fmt(\App\Services\Scraper\ScraperPackages::price($slug))]) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('scraper.actions.save_package') }}</button>
            </div>
            <input type="hidden" name="restart_period" value="0">
            <label class="field-check">
                <input type="checkbox" name="restart_period" value="1">
                <span>{{ __('scraper.fields.restart_period') }}</span>
            </label>
        </form>

        <form method="POST" action="{{ route('ops.sites.scraper.credits', $site) }}" class="ops-form" data-ops-pending data-reload-on-success>
            @csrf
            <input type="hidden" name="kind" value="pack">
            <div class="site-operation-line">
                <div class="field">
                    <label class="field-label" for="site_scraper_pack_reason">{{ __('scraper.fields.reason') }}</label>
                    <input id="site_scraper_pack_reason" class="field-input" type="text" name="reason" required minlength="3" maxlength="255" placeholder="{{ __('scraper.fields.pack_reason_placeholder') }}">
                </div>
                <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('scraper.actions.add_pack', ['credits' => $fmt(\App\Services\Scraper\ScraperPackages::packCredits()), 'days' => \App\Services\Scraper\ScraperPackages::packDays()]) }}</button>
            </div>
        </form>
    @else
        <p class="site-note">{{ __('scraper.readonly') }}</p>
    @endif

    <details class="site-technical-card" data-scraper-entries>
        <summary><span><strong>{{ __('scraper.entries.title') }}</strong></span><span class="site-disclosure-icon" aria-hidden="true"></span></summary>
        @if ($scraperEntries->isEmpty())
            <p class="muted">{{ __('scraper.entries.empty') }}</p>
        @else
            <div class="sites-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th>{{ __('scraper.entries.columns.at') }}</th>
                            <th>{{ __('scraper.entries.columns.type') }}</th>
                            <th>{{ __('scraper.entries.columns.credits') }}</th>
                            <th>{{ __('scraper.entries.columns.places') }}</th>
                            <th>{{ __('scraper.entries.columns.actor') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($scraperEntries as $entry)
                            <tr data-scraper-entry="{{ $entry->type }}">
                                <td>{{ $entry->created_at?->format('Y-m-d H:i') }}</td>
                                <td>
                                    {{ \Illuminate\Support\Facades\Lang::has('scraper.entries.types.'.$entry->type) ? __('scraper.entries.types.'.$entry->type) : $entry->type }}
                                    @if (is_array($entry->meta) && filled($entry->meta['reason'] ?? null) && ! in_array($entry->meta['reason'], ['period_start', 'period_end', 'wallet_opened'], true))
                                        <br><span class="muted">{{ \Illuminate\Support\Str::limit((string) $entry->meta['reason'], 80) }}</span>
                                    @endif
                                </td>
                                <td>{{ $entry->credits > 0 ? '+' : '' }}{{ $fmt($entry->credits) }}</td>
                                <td>{{ $entry->places !== 0 ? ($entry->places > 0 ? '+' : '').$fmt($entry->places) : '' }}</td>
                                <td class="muted">{{ str_starts_with((string) $entry->actor, 'user:') ? ($scraperActors[(int) substr((string) $entry->actor, 5)] ?? $entry->actor) : $entry->actor }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </details>
</article>
