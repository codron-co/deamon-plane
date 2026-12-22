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

    const listData = function (name) {
        const root = document.querySelector("[data-domain-list]");
        return root ? root.getAttribute(name) || "" : "";
    };

    const reasonText = function (reason) {
        try {
            const map = JSON.parse(listData("data-redirect-reasons") || "{}");
            return typeof map[reason] === "string" ? map[reason] : "";
        } catch (err) {
            return "";
        }
    };

    const writeHint = function (hint, text) {
        if (!hint) {
            return;
        }
        hint.textContent = text;
        hint.hidden = text === "";
    };

    // Own row: why an "on" host is not redirected yet, or "www.x still redirects" when x is off.
    // The www twin row: "redirects even though x is off", else its own reason.
    const settleHints = function (row, host, data) {
        const on = data.redirect_to_primary === true;
        const reason = typeof data.reason === "string" ? data.reason : null;
        const hint = row ? row.querySelector("[data-domain-redirect-hint]") : null;
        const own = on && reason && reason !== "off" ? reasonText(reason) : "";
        if (hint) {
            hint.setAttribute("data-own-hint", own);
        }
        const twinHost = host.indexOf("www.") === 0 ? "" : "www." + host;
        let text = own;
        if (text === "" && !on && twinHost !== "" && data.twin_redirected === true) {
            text = listData("data-redirect-twin-on").replace(":host", twinHost);
        }
        writeHint(hint, text);

        if (twinHost === "") {
            return;
        }
        const twinToggle = Array.prototype.find.call(
            document.querySelectorAll("[data-domain-redirect-toggle]"),
            function (el) {
                return el.getAttribute("data-domain-host") === twinHost;
            }
        );
        const twinRow = twinToggle ? twinToggle.closest("[data-domain-redirect-row]") : null;
        const twinHint = twinRow ? twinRow.querySelector("[data-domain-redirect-hint]") : null;
        if (twinHint) {
            writeHint(
                twinHint,
                !on && data.twin_redirected === true
                    ? listData("data-redirect-apex-off").replace(":host", host)
                    : twinHint.getAttribute("data-own-hint") || ""
            );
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
        settleHints(row, toggle.getAttribute("data-domain-host") || "", data);
        showMessage(typeof data.message === "string" ? data.message : "", data.type === "warning" ? "warning" : (data.type === "error" ? "error" : "status"));
        toggle.focus();
    });
})();
