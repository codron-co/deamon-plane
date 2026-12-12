<div class="ops-modal" data-ops-confirm-modal hidden>
    <div class="ops-modal-backdrop" data-ops-confirm-cancel tabindex="-1"></div>
    <div
        class="ops-modal-panel"
        data-ops-confirm-panel
        role="dialog"
        aria-modal="true"
        aria-labelledby="ops-confirm-title"
        tabindex="-1"
    >
        <div class="ops-modal-header">
            <strong id="ops-confirm-title" data-ops-confirm-title>{{ __('ops.confirm.title') }}</strong>
            <button type="button" class="ops-icon-btn" data-ops-confirm-cancel aria-label="{{ __('ops.confirm.close') }}">
                <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
            </button>
        </div>
        <div class="ops-modal-body">
            <p class="ops-confirm-message" data-ops-confirm-message></p>
            <dl class="ops-confirm-rows" data-ops-confirm-rows hidden></dl>
            <ul class="ops-confirm-notes" data-ops-confirm-notes hidden></ul>
        </div>
        <div class="ops-modal-footer">
            <button type="button" class="btn btn-ghost" data-ops-confirm-cancel>{{ __('ops.confirm.cancel') }}</button>
            <button type="button" class="btn btn-danger" data-ops-confirm-accept>{{ __('ops.confirm.accept') }}</button>
        </div>
    </div>
</div>
