(() => {
    'use strict';

    const modal = document.querySelector('[data-ops-confirm-modal]');
    if (! modal) {
        return;
    }

    const panel = modal.querySelector('[data-ops-confirm-panel]');
    const titleEl = modal.querySelector('[data-ops-confirm-title]');
    const messageEl = modal.querySelector('[data-ops-confirm-message]');
    const rowsEl = modal.querySelector('[data-ops-confirm-rows]');
    const notesEl = modal.querySelector('[data-ops-confirm-notes]');
    const contracts = window.PlaneOpsContracts;
    const acceptBtn = modal.querySelector('[data-ops-confirm-accept]');
    const cancelTriggers = modal.querySelectorAll('[data-ops-confirm-cancel]');

    /** @type {((value: boolean) => void)|null} */
    let resolver = null;
    /** @type {HTMLElement|null} */
    let previousFocus = null;

    const close = (result) => {
        modal.hidden = true;
        document.body.style.overflow = '';

        if (previousFocus instanceof HTMLElement) {
            previousFocus.focus();
        }

        const resolve = resolver;
        resolver = null;
        previousFocus = null;
        resolve?.(result);
    };

    /**
     * @param {{
     *   title?: string,
     *   message?: string,
     *   rows?: Array<[string, string]>,
     *   notes?: string[],
     *   confirmLabel?: string,
     *   danger?: boolean,
     * }} options
     * @returns {Promise<boolean>}
     */
    const ask = (options = {}) => {
        const title = options.title || 'Confirm';
        const rows = options.rows || [];
        // Label / value lines speak for themselves; the stock question is for a window without them.
        const message = options.message || (rows.length > 0 ? '' : 'Do you want to continue?');
        const confirmLabel = options.confirmLabel || (options.danger === false ? 'Confirm' : 'Delete');
        const danger = options.danger !== false;

        titleEl.textContent = title;
        messageEl.textContent = message;
        messageEl.hidden = message === '';
        contracts.renderConfirmDetails(document, rowsEl, notesEl, rows, options.notes || []);
        acceptBtn.textContent = confirmLabel;
        acceptBtn.classList.toggle('btn-danger', danger);
        acceptBtn.classList.toggle('btn-primary', ! danger);

        previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        panel?.focus();

        return new Promise((resolve) => {
            resolver = resolve;
        });
    };

    cancelTriggers.forEach((trigger) => {
        trigger.addEventListener('click', () => close(false));
    });

    acceptBtn.addEventListener('click', () => close(true));

    modal.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            close(false);
        }

        if (event.key !== 'Tab' || ! panel) {
            return;
        }

        const focusable = panel.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
        if (focusable.length === 0) {
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (! event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    /**
     * @param {HTMLFormElement} form
     */
    const isDeleteForm = (form) => {
        const methodInput = form.querySelector('input[name="_method"]');

        return methodInput instanceof HTMLInputElement
            && methodInput.value.toUpperCase() === 'DELETE';
    };

    /**
     * @param {HTMLFormElement} form
     * @param {HTMLElement|null} submitter
     */
    const confirmSource = (form, submitter) => {
        if (submitter && (submitter.dataset.confirm || submitter.hasAttribute('data-confirm'))) {
            return submitter;
        }

        return form;
    };

    /**
     * @param {HTMLFormElement} form
     * @param {HTMLElement} source
     */
    const readConfirmOptions = (form, source) => {
        const explicitMessage = source.dataset.confirm || '';
        const isDelete = isDeleteForm(form);
        const rows = contracts.confirmRows(source.dataset.confirmRows);

        return {
            title: source.dataset.confirmTitle || (isDelete ? 'Delete site' : 'Confirm'),
            message: explicitMessage || (rows.length > 0 ? '' : (isDelete
                ? 'Soft-delete this site? Coolify is not contacted.'
                : 'Do you want to continue?')),
            rows,
            notes: contracts.confirmNotes(source.dataset.confirmNotes),
            confirmLabel: source.dataset.confirmLabel || (isDelete ? 'Delete' : 'Confirm'),
            danger: source.dataset.confirmDanger !== 'false',
        };
    };

    /**
     * @param {HTMLFormElement} form
     * @param {HTMLElement|null} submitter
     */
    const needsConfirmation = (form, submitter) => {
        if (form.dataset.confirmSkip === 'true') {
            return false;
        }

        const source = confirmSource(form, submitter);
        if (source.dataset.confirm || source.hasAttribute('data-confirm')) {
            return true;
        }

        return isDeleteForm(form);
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (! (form instanceof HTMLFormElement)) {
            return;
        }

        const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;

        if (form.dataset.confirmApproved === 'true') {
            form.querySelectorAll('input[name="confirmed"]').forEach((input) => {
                if (input instanceof HTMLInputElement) {
                    input.value = '1';
                }
            });
            delete form.dataset.confirmApproved;

            return;
        }

        if (! needsConfirmation(form, submitter)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        const confirmed = await ask(readConfirmOptions(form, confirmSource(form, submitter)));
        if (! confirmed) {
            return;
        }

        form.dataset.confirmApproved = 'true';
        if (submitter instanceof HTMLButtonElement || submitter instanceof HTMLInputElement) {
            form.requestSubmit(submitter);
            return;
        }

        form.requestSubmit();
    }, true);

    window.PlaneConfirm = { ask };
})();
