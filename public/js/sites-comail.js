/*
 * CoMail card of the site page: after a send limit is saved, re-read the page
 * and swap only that domain's cell.
 */
(() => {
    "use strict";

    document.addEventListener("ops:ajax-success", async function (event) {
        const form = event.detail ? event.detail.form : null;
        const cell = form instanceof HTMLFormElement ? form.closest("[data-comail-rate-limit]") : null;
        if (!cell || !cell.id) {
            return;
        }

        try {
            const response = await fetch(window.location.pathname, { headers: { Accept: "text/html" }, credentials: "same-origin" });
            if (!response.ok) {
                return;
            }
            const fresh = new DOMParser().parseFromString(await response.text(), "text/html").getElementById(cell.id);
            if (!fresh) {
                return;
            }
            const next = document.importNode(fresh, true);
            cell.replaceWith(next);
            window.PlaneUI && window.PlaneUI.refresh && window.PlaneUI.refresh(next);
            const toggle = next.querySelector("summary");
            toggle && toggle.focus({ preventScroll: true });
        } catch (error) {
            // The value is saved; the cell shows it on the next page load.
        }
    });
})();
