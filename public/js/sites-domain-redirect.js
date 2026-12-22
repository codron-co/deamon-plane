(function () {
    "use strict";

    // Site detail → Domains. Each extra host has a "redirect to primary (301)" switch.
    // A toggle sends PATCH JSON and updates the row in place: no reload, no dialog
    // (the setting is reversible). The switch is disabled while the request runs and
    // falls back to its previous state when the request fails.

    const csrfToken = function () {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute("content") || "" : "";
    };

    const showMessage = function (message, type) {
        if (message && window.PlaneJobs && typeof window.PlaneJobs.showMessage === "function") {
            window.PlaneJobs.showMessage(message, type || "status");
        }
    };

    const requestFailed = function () {
        const root = document.querySelector("[data-domain-list]");
        return (root && root.getAttribute("data-redirect-error-label")) || "Request failed.";
    };

    const setHint = function (row, on, effective) {
        const hint = row ? row.querySelector("[data-domain-redirect-hint]") : null;
        if (hint) {
            hint.hidden = !(on && !effective);
        }
    };

    document.addEventListener("click", async function (event) {
        const toggle = event.target instanceof Element ? event.target.closest("[data-domain-redirect-toggle]") : null;
        if (!toggle || toggle.disabled || toggle.getAttribute("aria-busy") === "true") {
            return;
        }
        event.preventDefault();

        const row = toggle.closest("[data-domain-redirect-row]");
        const hint = row ? row.querySelector("[data-domain-redirect-hint]") : null;
        const wasOn = toggle.getAttribute("aria-checked") === "true";
        const hintWasHidden = hint ? hint.hidden : true;
        const enable = !wasOn;

        // Optimistic: flip now, settle from the response.
        toggle.setAttribute("aria-checked", enable ? "true" : "false");
        toggle.setAttribute("aria-busy", "true");
        toggle.disabled = true;
        if (row) {
            row.classList.add("is-busy");
        }

        let data = null;
        let ok = false;
        try {
            const response = await fetch(toggle.getAttribute("data-domain-redirect-url"), {
                method: "PATCH",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN": csrfToken(),
                },
                body: JSON.stringify({ enabled: enable }),
            });
            data = await response.json().catch(function () {
                return null;
            });
            ok = response.ok && data !== null && data.ok === true;
        } catch (err) {
            ok = false;
        }

        toggle.removeAttribute("aria-busy");
        toggle.disabled = false;
        if (row) {
            row.classList.remove("is-busy");
        }

        if (!ok) {
            toggle.setAttribute("aria-checked", wasOn ? "true" : "false");
            if (hint) {
                hint.hidden = hintWasHidden;
            }
            const message = data && typeof data.message === "string" && data.message !== "" ? data.message : requestFailed();
            showMessage(message, "error");
            toggle.focus();
            return;
        }

        const on = data.redirect_to_primary === true;
        toggle.setAttribute("aria-checked", on ? "true" : "false");
        setHint(row, on, data.effective === true);
        showMessage(typeof data.message === "string" ? data.message : "", data.type === "warning" ? "warning" : (data.type === "error" ? "error" : "status"));
        toggle.focus();
    });
})();
