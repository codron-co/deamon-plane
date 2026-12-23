/*
 * Mail customers: rows of first mailboxes on the create form, links shown once, and the mail panel
 * on the customer page. A link lives only in its input; nothing is stored.
 */
(function () {
    "use strict";

    const form = document.querySelector("[data-mail-customer-form]");
    if (form) {
        setupForm(form);
    }

    document.addEventListener("click", function (event) {
        const button = event.target.closest("[data-mail-copy]");
        if (button) {
            copy(button);
        }
    });
    document.addEventListener("focusin", function (event) {
        if (event.target.matches && event.target.matches("[data-mail-once-url]")) {
            event.target.select();
        }
    });

    const page = document.querySelector("[data-mail-customer-page]");
    if (page) {
        setupPage(page);
    }

    function setupForm(root) {
        const rows = root.querySelector("[data-mail-box-rows]");
        const template = root.querySelector("[data-mail-box-template]");
        const add = root.querySelector("[data-mail-box-add]");
        const domain = root.querySelector("[data-mail-domain]");
        let next = rows.children.length;

        const sync = function () {
            const value = domain.value.trim().toLowerCase().replace(/\.+$/, "") || "…";
            rows.querySelectorAll("[data-mail-domain-echo]").forEach(function (node) {
                node.textContent = "@" + value;
                node.title = "@" + value;
            });
            rows.querySelectorAll("[data-mail-box-remove]").forEach(function (button) {
                button.hidden = false;
            });
        };

        domain.addEventListener("input", sync);
        add.hidden = false;
        add.addEventListener("click", function () {
            const holder = document.createElement("template");
            holder.innerHTML = template.innerHTML.replaceAll("__INDEX__", String(next++));
            const row = holder.content.querySelector("[data-mail-box-row]");
            rows.append(row);
            sync();
            row.querySelector("input").focus();
        });
        rows.addEventListener("click", function (event) {
            const button = event.target.closest("[data-mail-box-remove]");
            if (!button) {
                return;
            }
            button.closest("[data-mail-box-row]").remove();
            const inputs = rows.querySelectorAll("input");
            (inputs[inputs.length - 1] || add).focus();
        });
        sync();

        const invalid = root.querySelector("[aria-invalid='true']");
        if (invalid) {
            invalid.focus();
        }
    }

    async function copy(button) {
        const input = button.parentElement.querySelector("[data-mail-once-url]");
        let done = false;
        try {
            await navigator.clipboard.writeText(input.value);
            done = true;
        } catch (error) {
            input.select();
            done = document.execCommand("copy");
        }
        if (done && window.PlaneJobs) {
            window.PlaneJobs.showMessage(button.dataset.copied, "status");
        }
    }

    function setupPage(root) {
        const holder = root.querySelector("[data-mail-customer-panel]");
        const once = root.querySelector("[data-mail-invite-once]");
        let panel = null;

        if (window.MailPanel) {
            const element = document.createElement("div");
            holder.append(element);
            panel = window.MailPanel.mount(element, JSON.parse(holder.dataset.mailCustomerPanel));
        } else {
            holder.querySelector("[data-mail-panel-missing]").hidden = false;
        }

        // A new package or domain changes what the panel offers.
        document.addEventListener("ops:ajax-success", function (event) {
            if (panel && event.detail && event.detail.form && root.contains(event.detail.form) && event.detail.form.closest("[data-ops-list-region]")) {
                panel.refresh();
            }
        });

        const refreshSide = function (source) {
            document.dispatchEvent(new CustomEvent("ops:ajax-success", { detail: { form: source, payload: { refresh_list: true } } }));
        };

        // A write in the panel changes the counts beside it. Plane measures them after
        // it has answered, so the column is read a moment later.
        let measured = 0;
        holder.addEventListener("mail-panel:changed", function () {
            window.clearTimeout(measured);
            measured = window.setTimeout(function () {
                const source = root.querySelector("[data-ops-list-region] form");
                if (source && !root.querySelector("[data-ops-list-region] details[open]")) {
                    refreshSide(source);
                }
            }, 1500);
        });

        root.addEventListener("submit", async function (event) {
            const source = event.target;
            if (!source.matches("[data-mail-invite]")) {
                return;
            }
            event.preventDefault();
            const button = source.querySelector("button[type='submit']");
            const error = source.querySelector("[data-mail-invite-error]");
            button.disabled = true;
            if (error) {
                error.hidden = true;
            }

            let payload = {};
            let ok = false;
            try {
                const response = await fetch(source.action, {
                    method: "POST",
                    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                    body: new FormData(source),
                    credentials: "same-origin",
                });
                payload = await response.json();
                ok = response.ok && payload.ok === true;
            } catch (failure) {
                payload = {};
            }
            button.disabled = false;

            if (!ok) {
                const first = payload.errors && Object.values(payload.errors)[0];
                const message = (first && first[0]) || payload.message || (document.querySelector("[data-ops-jobs]") || document.body).getAttribute("data-copy-request-failed") || "";
                if (error) {
                    error.textContent = message;
                    error.hidden = false;
                } else if (window.PlaneJobs) {
                    window.PlaneJobs.showMessage(message, "error");
                }
                return;
            }

            once.querySelector("[data-mail-once-url]").value = payload.once.manager_invite_url;
            once.querySelector("[data-mail-once-message]").textContent = payload.message;
            once.hidden = false;
            refreshSide(source);
            once.focus({ preventScroll: true });
            once.scrollIntoView({ block: "nearest" });
        });

        once.querySelector("[data-mail-once-dismiss]").addEventListener("click", function () {
            once.querySelector("[data-mail-once-url]").value = "";
            once.hidden = true;
        });
    }
}());
