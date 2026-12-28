/* Show or hide the password in a .field-password. The button stays hidden without this script. */
(function () {
    "use strict";

    document.querySelectorAll("[data-password-toggle]").forEach(function (button) {
        const wrap = button.closest(".field-password");
        const input = wrap ? wrap.querySelector("[data-password-input]") : null;
        if (!input) {
            return;
        }
        button.hidden = false;
        button.addEventListener("click", function () {
            const visible = input.type === "password";
            input.type = visible ? "text" : "password";
            const label = button.getAttribute(visible ? "data-label-hide" : "data-label-show");
            button.setAttribute("aria-label", label);
            button.setAttribute("title", label);
            button.setAttribute("aria-pressed", visible ? "true" : "false");
            input.focus();
        });
    });
})();
