(function () {
    "use strict";

    // Site detail → Altyapı → Bot Koruması. The card is injected by ops-lazy-panels.js,
    // so the handler is delegated. Picking a mode asks first (PlaneConfirm), posts JSON
    // and swaps the card with the answer; the page is never reloaded.

    const show = function (card, selector, text) {
        const node = card.querySelector(selector);
        if (node) {
            node.textContent = text || "";
            node.hidden = !text;
        }
    };

    // PlaneUI draws its own control over the select; this tells it the value moved back.
    const revert = function (select) {
        select.value = select.getAttribute("data-current") || "auto";
        select.dispatchEvent(new Event("change", { bubbles: true }));
    };

    document.addEventListener("change", async function (event) {
        const select = event.target instanceof Element ? event.target.closest("[data-bot-shield-mode]") : null;
        const root = select ? select.closest("[data-bot-shield]") : null;
        if (!root || select.value === select.getAttribute("data-current")) {
            return;
        }

        const panel = root.closest("[data-lazy-panel]");
        const mode = select.value;
        const option = select.options[select.selectedIndex];
        show(panel, "[data-bot-shield-failed]", "");

        if (window.PlaneConfirm && typeof window.PlaneConfirm.ask === "function") {
            const agreed = await window.PlaneConfirm.ask({
                title: root.getAttribute("data-confirm-title") || "",
                message: option.getAttribute("data-confirm") || "",
                confirmLabel: root.getAttribute("data-confirm-label") || "",
                danger: mode === "off",
            });
            if (!agreed) {
                revert(select);
                return;
            }
        }

        select.disabled = true;
        show(panel, "[data-bot-shield-status]", root.getAttribute("data-working-label"));

        let data = null;
        try {
            const token = document.querySelector('meta[name="csrf-token"]');
            const response = await fetch(root.getAttribute("data-url"), {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN": token ? token.getAttribute("content") || "" : "",
                },
                body: JSON.stringify({ mode: mode, fragment: true }),
            });
            data = await response.json().catch(function () {
                return null;
            });
        } catch (err) {
            data = null;
        }

        if (data && data.ok === true && typeof data.html === "string") {
            panel.innerHTML = data.html;
            if (window.PlaneUI && typeof window.PlaneUI.refresh === "function") {
                window.PlaneUI.refresh(panel);
            }
            show(panel, "[data-bot-shield-status]", data.message);
            return;
        }

        select.disabled = false;
        show(panel, "[data-bot-shield-status]", "");
        show(panel, "[data-bot-shield-failed]", (data && data.message) || root.getAttribute("data-error-label"));
        revert(select);
    });
})();
