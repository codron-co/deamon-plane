{{-- A link shown once: read-only field and copy button (public/js/mail-customers.js). --}}
<div class="mc-once">
    <input class="field-input" type="text" readonly value="{{ $url ?? '' }}" aria-label="{{ $label }}" data-mail-once-url>
    <button type="button" class="ops-icon-btn is-lg" data-mail-copy data-copied="{{ __('mail_customers.copied') }}" aria-label="{{ __('mail_customers.copy') }}" title="{{ __('mail_customers.copy') }}">
        <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M5.5 5.5v-3h8v8h-3M2.5 5.5h8v8h-8z" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/></svg>
    </button>
</div>
