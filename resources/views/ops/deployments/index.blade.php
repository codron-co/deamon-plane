@php
    $deployments = $deployments ?? collect();
    $coolifyAppUrl = $coolifyAppUrl ?? null;
@endphp
<section class="deployments-panel" aria-labelledby="deployments-heading">
    <div class="deployments-panel-head">
        <div>
            <h2 id="deployments-heading">{{ __('sites.deployments.title') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.lede', ['count' => $deployments->count()])])</h2>
        </div>
        <div class="form-actions">
            @if ($canSyncCoolify ?? false)
                <form
                    method="POST"
                    action="{{ route('ops.sites.sync', $site) }}"
                    data-ops-pending
                    data-confirm="{{ __('sites.detail.sync_confirm', ['name' => $site->name]) }}"
                    data-confirm-title="{{ __('sites.detail.sync_title') }}"
                    data-confirm-label="{{ __('sites.detail.sync') }}"
                    data-confirm-danger="false"
                >
                    @csrf
                    <button type="submit" class="btn btn-secondary btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('sites.detail.sync') }}</button>
                </form>
            @endif
            @if ($coolifyAppUrl)
                <a class="btn btn-ghost btn-sm" href="{{ $coolifyAppUrl }}" target="_blank" rel="noopener noreferrer">{{ __('sites.deployments.open_coolify') }}</a>
            @endif
        </div>
    </div>

    @php
        $waitingDeployments = $waitingDeployments ?? [];
        $canCancelWaiting = auth()->user()?->can('update', $site) ?? false;
    @endphp
    @if ($waitingDeployments !== [])
        <div class="deployments-waiting" data-deployments-waiting>
            <h3 class="deployments-waiting-title">{{ __('site_ops.queue.tab_title') }} @include('ops.dashboard._hint', ['text' => __('site_ops.queue.tab_hint')])</h3>
            <ul class="deployments-waiting-list">
                @foreach ($waitingDeployments as $entry)
                    @php($waiting = $entry['deployment'])
                    @php($waitingRef = $waiting->queue_action === \App\Enums\WaitingDeployAction::Pin ? (string) (($waiting->queue_payload ?? [])['ref'] ?? '') : '')
                    <li class="deployments-waiting-row" data-deployment-waiting="{{ $waiting->id }}">
                        <span class="status-chip status-waiting">{{ $waiting->status->label() }}</span>
                        <strong>{{ $waiting->queue_action?->label() ?? $waiting->trigger->label() }}</strong>
                        @if ($waitingRef !== '')
                            <code>{{ \Illuminate\Support\Str::limit($waitingRef, 12, '') }}</code>
                        @endif
                        <span class="muted">{{ __('site_ops.queue.position', ['position' => $entry['position']]) }}</span>
                        <span class="muted">{{ __('site_ops.queue.since', ['time' => ($waiting->queued_at ?? $waiting->created_at)?->timezone(config('app.timezone'))->format('H:i')]) }}</span>
                        @if ($waiting->requestedBy)
                            <span class="muted">{{ $waiting->requestedBy->name }}</span>
                        @endif
                        @if ($canCancelWaiting)
                            <form
                                method="POST"
                                action="{{ route('ops.sites.deployments.cancel-waiting', [$site, $waiting]) }}"
                                data-ops-pending
                                data-confirm="{{ __('site_ops.queue.cancel_confirm', ['name' => $site->name]) }}"
                                data-confirm-title="{{ __('site_ops.queue.cancel_title') }}"
                                data-confirm-label="{{ __('site_ops.queue.cancel') }}"
                                data-confirm-danger="false"
                            >
                                @csrf
                                <button type="submit" class="btn btn-ghost btn-sm" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_ops.queue.cancel') }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($deployments->isEmpty())
        <p class="muted">{{ __('sites.deployments.empty') }}</p>
    @else
        <div class="sites-table-wrap">
            <table class="ops-table deployments-table">
                <thead>
                    <tr>
                        <th class="deployments-col-status"><span class="ops-th-label">{{ __('sites.deployments.columns.status') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.status')])</span></th>
                        <th class="deployments-col-branch"><span class="ops-th-label">{{ __('sites.deployments.columns.branch') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.branch')])</span></th>
                        <th class="deployments-col-trigger"><span class="ops-th-label">{{ __('sites.deployments.columns.trigger') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.trigger')])</span></th>
                        <th class="deployments-col-commit"><span class="ops-th-label">{{ __('sites.deployments.columns.commit') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.commit')])</span></th>
                        <th class="deployments-col-duration"><span class="ops-th-label">{{ __('sites.deployments.columns.duration') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.duration')])</span></th>
                        <th class="deployments-col-started"><span class="ops-th-label">{{ __('sites.deployments.columns.started') }} @include('ops.dashboard._hint', ['text' => __('sites.deployments.column_hints.started')])</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($deployments as $deployment)
                        <tr data-href="{{ route('ops.sites.deployments.show', [$site, $deployment]) }}" tabindex="0">
                            <td class="deployments-col-status">
                                @php($headline = $deployment->failureHeadline())
                                <span
                                    class="status-chip status-{{ $deployment->status->value }}"
                                    @if (filled($deployment->error_message))
                                        title="{{ $deployment->error_message }}"
                                    @endif
                                >{{ $deployment->status->label() }}</span>
                                @if ($headline !== null)
                                    <div class="site-slug deployments-error-clip" data-deployment-headline>{{ $headline }}</div>
                                @endif
                            </td>
                            <td class="deployments-col-branch"><span class="branch-chip">{{ $deployment->channel->value }}</span></td>
                            <td class="deployments-col-trigger"><span class="site-name">{{ $deployment->trigger->label() }}</span></td>
                            <td class="deployments-col-commit">
                                @if ($deployment->shortSha() !== '')
                                    <code>{{ $deployment->shortSha() }}</code>
                                @else
                                    <span class="muted">{{ __('ops.none') }}</span>
                                @endif
                            </td>
                            <td class="deployments-col-duration">{{ $deployment->durationLabel() }}</td>
                            <td class="deployments-col-started muted">{{ $deployment->started_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?? __('ops.none') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
