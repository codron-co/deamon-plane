(function () {
    "use strict";

    const page = document.querySelector("[data-package-request-page]");
    if (!page) {
        return;
    }

    /* A decision swaps the page region only; the count in the menu is outside of it. */
    page.addEventListener("ops:list-updated", function () {
        const now = page.querySelector("[data-package-requests-now]");
        const count = now ? Number(now.getAttribute("data-package-requests-now")) : NaN;
        if (!Number.isInteger(count)) {
            return;
        }

        document.querySelectorAll("[data-package-requests-waiting]").forEach(function (badge) {
            badge.querySelector("[data-package-requests-waiting-value]").textContent = String(count);
            badge.hidden = count === 0;
        });
    });
})();
