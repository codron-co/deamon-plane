@php
    use App\Models\SiteAssistantRun;
    use App\Models\SiteAssistantSetting;
    use App\Services\SiteAssistant\Worker\AssistantLedger;
    use App\Services\SiteAssistant\Worker\AssistantModels;
    use App\Services\SiteAssistant\Worker\AssistantPause;
    use App\Services\SiteAssistant\Worker\ModelClient;

    $worker = SiteAssistantSetting::current();
    $spent = app(AssistantLedger::class)->spentMicros();
    $cap = $worker->monthlyCapMicros();
    $usd = static fn (int $micros, int $digits = 2): string => '$'.number_format($micros / 1_000_000, $digits, ',', '.');
    $workerState = match (true) {
        ! ModelClient::hasKey() => 'no_key',
        ! $worker->worker_enabled => 'off',
        $spent >= $cap => 'limit',
        AssistantPause::reason() !== null => 'paused',
        default => 'on',
    };
    // The browser only holds the lowest of all models; the server knows the chosen one.
    $lowest = min(array_map(SiteAssistantSetting::minCapUsd(...), array_keys(AssistantModels::names())));
    $runs = SiteAssistantRun::query()->with('site')->latest('started_at')->latest('id')->limit(10)->get();
    $tones = ['submitted' => 'status-active', 'asked' => 'status-active', 'handed_over' => '', 'running' => 'status-warning', 'died' => 'status-error'];
@endphp
<div class="site-assistant-worker" data-assistant-worker="{{ $workerState }}">
    <h3>{{ __('site_assistant.worker.title') }}</h3>
    <div class="site-assistant-fleet">
        <span class="status-chip {{ ['on' => 'status-active', 'paused' => 'status-warning', 'limit' => 'status-error', 'no_key' => 'status-warning'][$workerState] ?? '' }}">{{ __('site_assistant.worker.states.'.$workerState) }}</span>
        <span class="field-hint">{{ $workerState === 'no_key' ? __('site_assistant.worker.no_key_hint') : __('site_assistant.worker.hints.'.$workerState) }}</span>
        @if ($worker->worker_enabled || $workerState !== 'no_key')
            <form
                method="POST"
                action="{{ route('ops.site-assistant.worker') }}"
                data-ops-pending
                data-reload-on-success
                data-confirm="{{ __('site_assistant.worker.confirm_'.($worker->worker_enabled ? 'off' : 'on')) }}"
                data-confirm-title="{{ __('site_assistant.worker.turn_'.($worker->worker_enabled ? 'off' : 'on')) }}"
                data-confirm-label="{{ __('site_assistant.worker.turn_'.($worker->worker_enabled ? 'off' : 'on')) }}"
                data-confirm-danger="false"
            >
                @csrf
                @method('PUT')
                <input type="hidden" name="enabled" value="{{ $worker->worker_enabled ? '0' : '1' }}">
                <button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('site_assistant.worker.turn_'.($worker->worker_enabled ? 'off' : 'on')) }}</button>
            </form>
        @endif
    </div>

    <div class="site-assistant-spent">
        <span>{{ __('site_assistant.worker.spent', ['spent' => $usd($spent), 'cap' => $usd($cap)]) }}</span>
        <progress value="{{ min($spent, $cap) }}" max="{{ max(1, $cap) }}" aria-label="{{ __('site_assistant.worker.spent_label') }}"></progress>
    </div>

    <form method="POST" action="{{ route('ops.site-assistant.settings') }}" class="site-assistant-settings" data-field-errors data-ops-pending data-reload-on-success>
        @csrf
        @method('PUT')
        <div class="site-assistant-fields">
            <div class="field">
                <label class="field-label" for="assistant-model">{{ __('site_assistant.worker.fields.model') }}</label>
                <select id="assistant-model" class="field-input" name="model">
                    @foreach (AssistantModels::names() as $id => $name)
                        <option value="{{ $id }}" @selected(old('model', $worker->modelId()) === $id)>{{ $id === AssistantModels::DEFAULT ? __('site_assistant.worker.default_model', ['name' => $name]) : $name }}</option>
                    @endforeach
                </select>
            </div>
            @foreach (['monthly_cap_usd', 'site_cap_usd', 'request_cap_usd'] as $field)
                <div class="field">
                    <label class="field-label" for="assistant-{{ $field }}">{{ __('site_assistant.worker.fields.'.$field) }}</label>
                    <input id="assistant-{{ $field }}" class="field-input" type="number" name="{{ $field }}" value="{{ old($field, number_format($worker->{$field}, 2, '.', '')) }}" min="{{ $lowest }}" max="{{ SiteAssistantSetting::MAX_MONTHLY_CAP_USD }}" step="0.01" required>
                    @error($field)<p class="field-error">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
        <p class="field-hint">{{ __('site_assistant.worker.caps_hint', ['max' => SiteAssistantSetting::MAX_MONTHLY_CAP_USD]) }}</p>
        <button type="submit" class="btn btn-secondary" data-pending-label="{{ __('ops.actions.working') }}">{{ __('ops.actions.save') }}</button>
    </form>

    <h3>{{ __('site_assistant.worker.runs.title') }}</h3>
    @if ($runs->isEmpty())
        <p class="field-hint">{{ __('site_assistant.worker.runs.empty') }}</p>
    @else
        <div class="ops-table-wrap seo-pro-usage">
            <table class="ops-table">
                <thead>
                    <tr>
                        @foreach (['site', 'when', 'result', 'model', 'tools', 'time', 'cost'] as $column)
                            <th scope="col">{{ __('site_assistant.worker.runs.'.$column) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        @php
                            $outcome = $run->outcome();
                            $reasonKey = 'site_assistant.worker.reasons.'.$run->reason;
                        @endphp
                        <tr>
                            <td>{{ $run->site?->name ?? __('ops.none') }}</td>
                            <td data-label="{{ __('site_assistant.worker.runs.when') }}">{{ $run->started_at?->timezone(config('app.timezone'))->format('d.m.Y H:i') }}</td>
                            <td data-label="{{ __('site_assistant.worker.runs.result') }}"><span><span class="status-chip {{ $tones[$outcome] ?? 'status-warning' }}">{{ __('site_assistant.worker.results.'.$outcome) }}</span>@if ($run->reason) <small class="muted">{{ \Illuminate\Support\Facades\Lang::has($reasonKey) ? __($reasonKey) : $run->reason }}</small>@endif</span></td>
                            <td class="is-minor" data-label="{{ __('site_assistant.worker.runs.model') }}">{{ AssistantModels::names()[$run->model] ?? $run->model }}</td>
                            <td class="is-minor" data-label="{{ __('site_assistant.worker.runs.tools') }}">{{ $run->tool_calls }}</td>
                            <td data-label="{{ __('site_assistant.worker.runs.time') }}">{{ $run->seconds() === null ? '–' : __('site_assistant.worker.runs.seconds', ['count' => $run->seconds()]) }}</td>
                            <td data-label="{{ __('site_assistant.worker.runs.cost') }}">{{ $usd($run->bookedMicros(), 3) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
