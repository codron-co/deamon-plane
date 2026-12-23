{{-- The key itself comes as a file: it is never on the screen, and no old value is printed. --}}
@if ($kind === 'apns')
    <div class="site-operation-line">
        <div class="field">
            <label class="field-label" for="{{ $prefix }}-key-id">{{ __('push_gateway.fields.key_id') }}</label>
            <input id="{{ $prefix }}-key-id" class="field-input" type="text" name="key_id" required maxlength="10" pattern="[A-Z0-9]{10}" autocomplete="off" spellcheck="false">
        </div>
        <div class="field">
            <label class="field-label" for="{{ $prefix }}-team-id">{{ __('push_gateway.fields.team_id') }}</label>
            <input id="{{ $prefix }}-team-id" class="field-input" type="text" name="team_id" required maxlength="10" pattern="[A-Z0-9]{10}" autocomplete="off" spellcheck="false">
        </div>
    </div>
    @if ($withEnvironment)
        <div class="field">
            <label class="field-label" for="{{ $prefix }}-environment">{{ __('push_gateway.fields.environment') }}</label>
            <select id="{{ $prefix }}-environment" class="field-input" name="environment">
                @foreach (\App\Models\PushCredential::ENVIRONMENTS as $environment)
                    <option value="{{ $environment }}">{{ __('push_gateway.environments.'.$environment) }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div class="field">
        <label class="field-label" for="{{ $prefix }}-file">{{ __('push_gateway.fields.key_file') }}</label>
        <input id="{{ $prefix }}-file" class="field-input" type="file" name="key_file" accept=".p8" required>
    </div>
@else
    <div class="field">
        <label class="field-label" for="{{ $prefix }}-file">{{ __('push_gateway.fields.account_file') }}</label>
        <input id="{{ $prefix }}-file" class="field-input" type="file" name="account_file" accept=".json,application/json" required>
    </div>
@endif
