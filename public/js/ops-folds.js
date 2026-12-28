/**
 * Sections that open on request (settings, package modules) and the photo field.
 * Without this script every section still opens by its own title.
 */
(function () {
    "use strict";

    const KEY = "plane.settings.open";

    const readOpen = function () {
        try { return JSON.parse(window.sessionStorage.getItem(KEY) || "[]"); } catch (error) { return []; }
    };

    const setupSettings = function () {
        const folds = Array.from(document.querySelectorAll("[data-settings-fold]"));
        if (!folds.length) { return; }
        const search = document.querySelector("[data-ops-settings-search]");
        const name = function (fold) { return fold.getAttribute("data-settings-fold"); };
        const searching = function () { return !!search && search.value.trim() !== ""; };

        // A saved form reloads the page: what was open stays open in this tab.
        const saved = readOpen();
        folds.forEach(function (fold) {
            if (saved.includes(name(fold))) { fold.open = true; }
            fold.addEventListener("toggle", function () {
                if (searching()) { return; }
                try {
                    window.sessionStorage.setItem(KEY, JSON.stringify(folds.filter(function (item) { return item.open; }).map(name)));
                } catch (error) { /* Storage is off: sections start closed. */ }
            });
        });

        const reveal = function (hash) {
            const target = hash.length > 1 ? document.getElementById(decodeURIComponent(hash.slice(1))) : null;
            const fold = target && target.closest("[data-settings-fold]");
            if (fold && !fold.open) {
                fold.open = true;
                target.scrollIntoView({ block: "start" });
            }
        };
        reveal(window.location.hash);
        window.addEventListener("hashchange", function () { reveal(window.location.hash); });
        // The same address twice in a row fires no hashchange.
        document.addEventListener("click", function (event) {
            const link = event.target.closest("[data-settings-jump]");
            if (link) { reveal(link.hash); }
        });

        if (search) {
            let before = null;
            search.addEventListener("input", function () {
                if (searching()) {
                    before = before || folds.map(function (fold) { return fold.open; });
                    folds.forEach(function (fold) { fold.open = true; });
                } else if (before) {
                    folds.forEach(function (fold, index) { fold.open = before[index]; });
                    before = null;
                }
            });
        }
    };

    const setupCheckGroups = function () {
        const phone = window.matchMedia("(max-width: 767px)").matches;
        document.querySelectorAll("[data-check-group]").forEach(function (group) {
            if (phone) { group.open = false; }
            const count = group.querySelector("[data-check-count]");
            group.addEventListener("change", function () {
                const boxes = Array.from(group.querySelectorAll("input[type=checkbox]"));
                count.textContent = boxes.filter(function (box) { return box.checked; }).length + "/" + boxes.length;
            });
        });
    };

    const setupFilePicks = function () {
        document.querySelectorAll("[data-file-pick]").forEach(function (input) {
            const label = input.parentElement.querySelector("[data-file-name]");
            input.addEventListener("change", function () {
                label.textContent = input.files.length ? input.files[0].name : label.getAttribute("data-empty");
            });
        });
    };

    setupSettings();
    setupCheckGroups();
    setupFilePicks();
})();
