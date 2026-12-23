@php($prefix = "mailboxes.{$index}.")
<div class="mc-box-row" data-mail-box-row>
    <input class="field-input" name="mailboxes[{{ $index }}][local_part]" value="{{ $box['local_part'] ?? '' }}" maxlength="64" autocapitalize="none" autocomplete="off" spellcheck="false" aria-label="{{ __('mail_customers.create.local_part') }}" @if ($errors->has($prefix.'local_part')) aria-invalid="true" @endif>
    <span class="mc-box-domain" data-mail-domain-echo>{{ '@'.(old('domain') ?: '…') }}</span>
    <select class="field-input mc-box-quota" name="mailboxes[{{ $index }}][quota_mb]" aria-label="{{ __('mail_customers.create.quota') }}">
        <option value="">{{ __('mail_customers.create.quota_default') }}</option>
        @foreach ([1, 2, 5, 10, 20, 50] as $gb)
            <option value="{{ $gb * 1024 }}" @selected((string) ($box['quota_mb'] ?? '') === (string) ($gb * 1024))>{{ $gb }} GB</option>
        @endforeach
    </select>
    <button type="button" class="ops-icon-btn mc-box-remove" data-mail-box-remove hidden aria-label="{{ __('mail_customers.create.remove_box') }}" title="{{ __('mail_customers.create.remove_box') }}">
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
    </button>
    @foreach (['local_part', 'quota_mb'] as $field)
        @if ($errors->has($prefix.$field)) <p class="field-error" role="alert">{{ $errors->first($prefix.$field) }}</p> @endif
    @endforeach
</div>
