(function () {
    "use strict";

    const card = document.querySelector("[data-site-package]");
    if (!card) {
        return;
    }

    const PENDING_POLL_MS = 4000;
    const PENDING_POLLS = 6;
    let polls = 0;
    let timer = null;

    const setOpen = function (open) {
        const editor = card.querySelector("[data-package-editor]");
        const toggle = card.querySelector("[data-package-edit]");
        if (!editor || !toggle) {
            return;
        }
        editor.hidden = !open;
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
    };

    const isOpen = function () {
        const editor = card.querySelector("[data-package-editor]");
        return Boolean(editor && !editor.hidden);
    };

    /* Re-read the card in place: the page, its tab and its scroll stay as they are. */
    const refresh = async function (keepOpen) {
        try {
            const response = await fetch(card.getAttribute("data-panel-url"), {
                headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }
            card.innerHTML = await response.text();
            if (window.PlaneUI && typeof window.PlaneUI.refresh === "function") {
                window.PlaneUI.refresh(card);
            }
            setOpen(keepOpen);
            pollWhilePending();
        } catch (error) {
            window.PlaneJobs && window.PlaneJobs.showMessage(card.getAttribute("data-refresh-failed"), "error");
        }
    };

    /* A saved change reaches the CMS from the queue; show its outcome without a click. */
    const pollWhilePending = function () {
        window.clearTimeout(timer);
        if (polls <= 0 || !card.querySelector('[data-package-push-state="pending"]')) {
            return;
        }
        timer = window.setTimeout(function () {
            if (document.hidden || isOpen()) {
                // Never swap the form under somebody who is typing.
                pollWhilePending();
                return;
            }
            polls -= 1;
            refresh(false);
        }, PENDING_POLL_MS);
    };

    document.addEventListener("ops:ajax-success", function (event) {
        const form = event.detail ? event.detail.form : null;
        if (!(form instanceof HTMLFormElement) || !card.contains(form)) {
            return;
        }
        polls = PENDING_POLLS;
        refresh(form.hasAttribute("data-package-keep-open"));
    });

    card.addEventListener("click", function (event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        if (target.closest("[data-package-edit]")) {
            setOpen(!isOpen());
            if (isOpen()) {
                const first = card.querySelector("[data-package-editor] .field-input:not([hidden]), [data-package-editor] button");
                first && first.focus({ preventScroll: true });
            }
        } else if (target.closest("[data-package-edit-close]")) {
            setOpen(false);
            const toggle = card.querySelector("[data-package-edit]");
            toggle && toggle.focus();
        }
    });

    card.addEventListener("change", function (event) {
        const target = event.target;
        if (!(target instanceof HTMLSelectElement)) {
            return;
        }
        if (target.hasAttribute("data-package-discount-type")) {
            const field = card.querySelector("[data-package-discount-value]");
            if (field) {
                field.hidden = target.value === "none";
            }
        } else if (target.hasAttribute("data-package-addon-select")) {
            target.form.action = target.value;
        }
    });
})();
