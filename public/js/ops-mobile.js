/*
 * Small-screen behaviour shared by every Plane page.
 *
 * Tables: a table that does not fit its box turns into one card per row (always on
 * a phone, on a tablet only when it overflows). The column names come from the
 * header, so a view needs no extra markup. Without this script the table scrolls.
 *
 * Menus: a popover that would open past an edge of the screen is moved back inside.
 *
 * Scrollers: tab strips, segments and tables say which side has more to see
 * (data-more), and the active tab is brought into view.
 */
(function (root, factory) {
    "use strict";
    const api = factory();
    if (typeof module === "object" && module.exports) {
        module.exports = api;
        return;
    }
    api.start(root.document, root);
})(typeof self !== "undefined" ? self : this, function () {
    "use strict";

    const PHONE = 760;
    const TABLET = 1024;
    // These tables already have a card layout of their own.
    const OWN_LAYOUT = ".mc-table, .market-table, .site-packages-table, .seo-pro-usage table, .seo-pro-usage, [data-sites-view] .ops-table";
    const SCROLLERS = ".site-section-nav, .plane-segment, .env-defaults-tabs, .sites-table-wrap, .ops-table-wrap";
    const CONTROLS = "a, button, input:not([type=hidden]), select, textarea, summary";

    const cleanLabel = function (text) {
        return String(text || "").replace(/\s+/g, " ").trim();
    };

    const isEmptyText = function (text) {
        return /^[\s\-–—]*$/.test(String(text || ""));
    };

    /**
     * What each cell of a row is, from plain facts about the cells.
     *
     * @param {Array<{check: boolean, name: boolean, chipOnly: boolean, chipLead: boolean, actions: boolean, empty: boolean, field: boolean, span: boolean}>} cells
     * @returns {string[]} check | title | status | note | actions | field | empty | meta
     */
    const cellRoles = function (cells) {
        const plain = function (cell) {
            return !cell.check && !cell.actions && !cell.span;
        };
        let title = cells.findIndex(function (cell) { return plain(cell) && cell.name; });
        if (title === -1) {
            title = cells.findIndex(function (cell) { return plain(cell) && !cell.chipOnly && !cell.chipLead && !cell.empty && !cell.field; });
        }
        let status = -1;
        cells.forEach(function (cell, index) {
            // The last chip wins: kind and role come first, the state comes after them.
            if (index !== title && plain(cell) && cell.chipOnly) {
                status = index;
            }
        });

        return cells.map(function (cell, index) {
            if (cell.check) { return "check"; }
            if (index === title) { return "title"; }
            if (index === status) { return "status"; }
            if (cell.actions) { return "actions"; }
            if (cell.field || cell.span) { return "field"; }
            // A state with its reason under it needs the whole line.
            if (cell.chipLead) { return "note"; }
            return cell.empty ? "empty" : "meta";
        });
    };

    /** Cards on a phone, and on a tablet when the table is wider than its box. */
    const wantsCards = function (viewport, tableWidth, boxWidth) {
        if (viewport <= PHONE) { return true; }
        return viewport <= TABLET && tableWidth > boxWidth + 1;
    };

    /** How far a box must move to sit between the edges, `gap` px away from both. */
    const shiftInside = function (start, end, min, max, gap) {
        if (start < min + gap) { return min + gap - start; }
        // Never past the start edge, also when the box is larger than the room.
        return end > max - gap ? Math.max(min + gap - start, max - gap - end) : 0;
    };

    const headerLabels = function (table) {
        const row = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
        const labels = [];
        Array.prototype.forEach.call(row ? row.cells : [], function (cell) {
            const copy = cell.cloneNode(true);
            copy.querySelectorAll(".site-hint, .ops-hint, [role=tooltip], .visually-hidden, .sr-only, svg, input").forEach(function (node) {
                node.remove();
            });
            const label = cleanLabel(copy.textContent);
            for (let i = 0; i < (cell.colSpan || 1); i += 1) {
                labels.push(label);
            }
        });
        return labels;
    };

    const describe = function (cell, label, row) {
        const controls = Array.prototype.slice.call(cell.querySelectorAll(CONTROLS));
        const seen = cell.cloneNode(true);
        seen.querySelectorAll(".visually-hidden, .sr-only").forEach(function (node) { node.remove(); });
        const text = cleanLabel(seen.textContent);
        const chips = cell.querySelectorAll(".status-chip");
        const check = controls.length === 1 && controls[0].type === "checkbox" && text === "";
        const wide = controls.some(function (control) {
            return control.matches("select, textarea, input:not([type=checkbox]):not([type=radio])");
        });
        const chipOnly = chips.length === 1 && cleanLabel(chips[0].textContent) === text;
        const actions = !check && !wide && (cell.matches(".ops-row-actions, .ops-table-actions") || (label === "" && controls.length > 0));
        return {
            check: check,
            name: cell.querySelector(".site-name") !== null,
            chipOnly: chipOnly,
            chipLead: !chipOnly && cell.firstElementChild !== null && cell.firstElementChild.matches(".status-chip"),
            actions: actions,
            empty: controls.length === 0 && isEmptyText(text) && !cell.querySelector("img, svg, progress"),
            field: wide,
            span: cell.colSpan > 1,
            // "Open" repeats what a tap on the card already does.
            repeatsRow: actions && controls.length === 1 && controls[0].tagName === "A" && row.dataset.href !== undefined && controls[0].href === new URL(row.dataset.href, row.baseURI).href,
        };
    };

    const markRows = function (table) {
        const labels = headerLabels(table);
        table.setAttribute("role", "table");
        Array.prototype.forEach.call(table.tBodies, function (body) {
            body.setAttribute("role", "rowgroup");
            Array.prototype.forEach.call(body.rows, function (row) {
                row.setAttribute("role", "row");
                let column = 0;
                const cells = Array.prototype.slice.call(row.cells);
                const at = cells.map(function (cell) {
                    const label = labels[column] || "";
                    column += cell.colSpan || 1;
                    return label;
                });
                const facts = cells.map(function (cell, index) { return describe(cell, at[index], row); });
                cellRoles(facts).forEach(function (role, index) {
                    const cell = cells[index];
                    cell.setAttribute("role", "cell");
                    cell.dataset.cell = facts[index].repeatsRow ? "repeat" : role;
                    if (at[index] !== "" && !facts[index].span) {
                        cell.dataset.label = at[index];
                    }
                });
            });
        });
    };

    const start = function (document, window) {
        const watched = new WeakSet();
        const resize = "ResizeObserver" in window ? new window.ResizeObserver(function (entries) {
            entries.forEach(function (entry) { refreshBox(entry.target); });
        }) : null;

        const layout = function (table) {
            const box = table.parentElement;
            const viewport = document.documentElement.clientWidth;
            let cards = viewport <= PHONE;
            if (!cards && viewport <= TABLET) {
                table.classList.remove("is-cards");
                cards = wantsCards(viewport, table.scrollWidth, box.clientWidth);
            }
            table.classList.toggle("is-cards", cards);
            box.classList.toggle("has-cards", cards);
        };

        const edges = function (box) {
            const hidden = box.scrollWidth - box.clientWidth;
            const left = Math.abs(box.scrollLeft);
            const more = hidden <= 2 ? "" : (left > 2 ? "start " : "") + (left < hidden - 2 ? "end" : "");
            if (more === "") {
                delete box.dataset.more;
            } else {
                box.dataset.more = more.trim();
            }
        };

        const refreshBox = function (box) {
            const table = box.querySelector(":scope > table.ops-table");
            if (table && !table.matches(OWN_LAYOUT)) {
                layout(table);
            }
            edges(box);
        };

        const scan = function () {
            document.querySelectorAll("table.ops-table").forEach(function (table) {
                if (!table.matches(OWN_LAYOUT) && table.tHead) {
                    markRows(table);
                    layout(table);
                }
            });
            document.querySelectorAll(SCROLLERS).forEach(function (box) {
                if (!watched.has(box)) {
                    watched.add(box);
                    box.addEventListener("scroll", function () { edges(box); }, { passive: true });
                    if (resize) { resize.observe(box); }
                    const active = box.querySelector(":scope > .is-active, :scope > [aria-current], :scope > [aria-selected=true]");
                    if (active && box.scrollWidth > box.clientWidth) {
                        box.scrollLeft = active.offsetLeft - box.offsetLeft - (box.clientWidth - active.offsetWidth) / 2;
                    }
                }
                edges(box);
            });
        };

        let queued = false;
        const queue = function () {
            if (queued) { return; }
            queued = true;
            window.requestAnimationFrame(function () {
                queued = false;
                scan();
            });
        };

        document.addEventListener("toggle", function (event) {
            const menu = event.target;
            if (!menu.open || !menu.matches || !menu.matches("[data-ops-action-menu]")) { return; }
            const popover = menu.querySelector(".ops-action-popover");
            if (!popover) { return; }
            popover.style.translate = "";
            const box = popover.getBoundingClientRect();
            // The page area clips its content, so next to an open sidebar its edge counts, not the screen's.
            const area = (menu.closest(".ops-main") || document.documentElement).getBoundingClientRect();
            const x = shiftInside(box.left, box.right, Math.max(0, area.left), Math.min(document.documentElement.clientWidth, area.right), 8);
            const y = shiftInside(box.top, box.bottom, 0, window.innerHeight, 8);
            if (x !== 0 || y !== 0) {
                popover.style.translate = Math.round(x) + "px " + Math.round(y) + "px";
            }
        }, true);

        scan();
        // Lists, panels and rows arrive later (filters, lazy tabs, saved rows).
        new window.MutationObserver(function (records) {
            const relevant = records.some(function (record) {
                return Array.prototype.some.call(record.addedNodes, function (node) {
                    return node.nodeType === 1 && (node.matches("table, tr, td, tbody, " + SCROLLERS) || node.querySelector("table, " + SCROLLERS) !== null || node.closest("td") !== null);
                });
            });
            if (relevant) { queue(); }
        }).observe(document.body, { childList: true, subtree: true });
        if (!resize) { window.addEventListener("resize", queue); }
    };

    return { cellRoles: cellRoles, wantsCards: wantsCards, shiftInside: shiftInside, isEmptyText: isEmptyText, start: start };
});
