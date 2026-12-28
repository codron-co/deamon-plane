(() => {
    "use strict";

    const STORAGE_KEY = "planeOpsJobs";
    const DISMISS_KEY = "planeOpsJobsDismissed";
    const FAILED_KEY = "planeOpsJobsFailedOnly";
    const DISMISS_MS = 30000;

    const root = document.querySelector("[data-ops-jobs]");
    if (!root) {
        window.PlaneJobs = { track: function () {}, showMessage: function () {} };
        return;
    }

    const listEl = root.querySelector("[data-ops-jobs-list]");
    const bodyEl = root.querySelector("[data-ops-jobs-body]");
    const summaryEl = root.querySelector("[data-ops-jobs-summary]");
    const queueEl = root.querySelector("[data-ops-jobs-queue]");
    const countEl = root.querySelector("[data-ops-jobs-count]");
    const toggleBtn = root.querySelector("[data-ops-jobs-toggle]");
    const minimizeBtn = root.querySelector("[data-ops-jobs-minimize]");
    const closeBtn = root.querySelector("[data-ops-jobs-close]");
    const failedBtn = root.querySelector("[data-ops-jobs-failed]");
    const canWrite = root.getAttribute("data-can-write") === "1";
    const indexUrl = root.getAttribute("data-jobs-index") || "/jobs";
    const showBase = (root.getAttribute("data-jobs-show") || "/jobs").replace(/\/$/, "");
    const destroyBase = (root.getAttribute("data-jobs-destroy") || "/jobs").replace(/\/$/, "");
    const deployCancelBase = (root.getAttribute("data-jobs-deploy-cancel") || "/jobs/deployments").replace(/\/$/, "");
    const deployForceBase = (root.getAttribute("data-jobs-deploy-force") || "/jobs/deployments").replace(/\/$/, "");
    const coolifyCancelBase = (root.getAttribute("data-jobs-coolify-cancel") || "/jobs/coolify-deployments").replace(/\/$/, "");
    const coolifyForceBase = (root.getAttribute("data-jobs-coolify-force") || "/jobs/coolify-deployments").replace(/\/$/, "");

    const readInt = function (attr, fallback) {
        const parsed = parseInt(root.getAttribute(attr) || "", 10);
        return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
    };

    /*
     * Every /jobs poll costs a Coolify read per connection, so a forgotten tab on a
     * 10-minute build used to be hundreds of requests — the same pressure behind the
     * "Too Many Attempts." incident. The interval therefore grows while nothing
     * changes, and drops back to the fast tier the moment a row moves.
     */
    const contracts = window.PlaneOpsContracts;

    const POLL_FAST_MS = readInt("data-poll-fast-ms", 1500);
    const POLL_SLOW_MS = Math.max(POLL_FAST_MS, readInt("data-poll-slow-ms", 5000));
    const POLL_MAX_MS = Math.max(POLL_SLOW_MS, readInt("data-poll-max-ms", 10000));
    const POLL_TIERS = [POLL_FAST_MS, POLL_SLOW_MS, POLL_MAX_MS];
    const POLL_SLOW_AFTER = readInt("data-poll-slow-after", 8);

    let trackedIds = new Set();
    let jobsById = new Map();
    let dismissedIds = new Set();
    let dismissTimers = new Map();
    let messages = [];
    let pollTimer = null;
    let pollTier = 0;
    let unchangedPolls = 0;
    let lastSignature = null;
    let polling = false;
    /* An open panel covers half a phone or tablet screen, so there it opens only on request. */
    const onSmallScreen = function () {
        return window.matchMedia("(max-width: 1023px)").matches;
    };
    let collapsed = onSmallScreen();
    let dismissed = false;
    let failedOnly = false;
    let messageSeq = 0;
    let actionBusy = new Set();
    /* Fleet queue line from the last payload: "1 derleniyor · 22 kuyrukta". */
    let queueLabel = "";
    /* Rendered rows keyed by job id, so a poll can patch instead of rebuild. */
    const rowStates = new Map();

    const copy = function (key, fallback) {
        return root.getAttribute("data-copy-" + key) || fallback;
    };

    const csrfToken = function () {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute("content") : "";
    };

    const readStorage = function () {
        try {
            const parsed = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || "[]");
            return Array.isArray(parsed) ? parsed.filter(function (id) { return typeof id === "string"; }) : [];
        } catch (error) {
            return [];
        }
    };

    const writeStorage = function () {
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify(Array.from(trackedIds)));
        } catch (error) {
            /* sessionStorage can be unavailable */
        }
    };

    const readDismissed = function () {
        try {
            const parsed = JSON.parse(sessionStorage.getItem(DISMISS_KEY) || "[]");
            return Array.isArray(parsed) ? parsed.filter(function (id) { return typeof id === "string"; }) : [];
        } catch (error) {
            return [];
        }
    };

    const writeDismissed = function () {
        try {
            sessionStorage.setItem(DISMISS_KEY, JSON.stringify(Array.from(dismissedIds)));
        } catch (error) {
            /* sessionStorage can be unavailable */
        }
    };

    const isActive = function (status) {
        return status === "queued" || status === "running";
    };

    const isTerminal = function (status) {
        return status === "completed" || status === "failed" || status === "cancelled";
    };

    const statusLabel = function (status) {
        if (status === "queued") {
            return copy("queued", "Queued");
        }
        if (status === "running") {
            return copy("running", "Running");
        }
        if (status === "failed") {
            return copy("failed", "Failed");
        }
        if (status === "cancelled") {
            return copy("cancelled", "Cancelled");
        }
        return copy("completed", "Done");
    };

    const fetchJson = async function (url, options) {
        const opts = options || {};
        const headers = {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-CSRF-TOKEN": csrfToken(),
        };
        if (opts.method && opts.method !== "GET") {
            headers["Content-Type"] = "application/json";
        }

        const response = await fetch(url, {
            credentials: "same-origin",
            method: opts.method || "GET",
            headers: headers,
            body: opts.body || undefined,
        });

        if (response.status === 403 || response.status === 401) {
            return null;
        }

        const payload = await response.json().catch(function () {
            return {};
        });

        if (response.status === 419) {
            throw new Error(copy("session", "Session expired. Refresh the page."));
        }

        if (!response.ok) {
            throw new Error(payload.message || copy("request-failed", "Request failed."));
        }

        return payload;
    };

    const applyLiveResults = function (job) {
        if (!job || job.type !== "sites.live_sync" || !job.result || !Array.isArray(job.result.sites)) {
            return;
        }

        job.result.sites.forEach(function (row) {
            if (!row || !row.id) {
                return;
            }

            const tr = document.querySelector('tr[data-site-id="' + row.id + '"]');
            if (!tr) {
                return;
            }

            const chip = tr.querySelector("[data-live-chip]");
            if (chip) {
                chip.textContent = row.live_label || "";
                chip.className = "status-chip status-" + (row.live_tone || "unknown");
            }

            if (row.favicon && window.PlaneFavicon && typeof window.PlaneFavicon.refresh === "function") {
                const mark = tr.querySelector("[data-favicon-host]");
                if (mark) {
                    window.PlaneFavicon.refresh(mark, row.favicon);
                }
            }
        });
    };

    const applyPublishResults = function (job) {
        if (!job || job.type !== "sites.bulk_publish_status" || !job.result || !Array.isArray(job.result.sites)) {
            return;
        }

        job.result.sites.forEach(function (row) {
            if (!row || !row.id) {
                return;
            }

            const chip = document.querySelector('tr[data-site-id="' + row.id + '"] [data-publish-chip]');
            if (!chip) {
                return;
            }

            chip.textContent = row.publish_label || "";
            chip.className = "status-chip status-" + (row.publish_tone || "unknown");
        });
    };

    const applyAppHealthResults = function (job) {
        if (!job || job.type !== "sites.bulk_app_health_fix" || !job.result || !Array.isArray(job.result.sites)) {
            return;
        }

        job.result.sites.forEach(function (health) {
            if (!health || !health.site_id) {
                return;
            }

            const chip = document.querySelector('tr[data-site-id="' + health.site_id + '"] [data-app-health-copy]');
            if (!chip) {
                return;
            }

            chip.textContent = health.label || "";
            chip.className = "status-chip status-" + (health.tone === "ok" ? "ok" : (health.tone === "error" ? "error" : "unknown"));
            chip.setAttribute("data-copy-text", health.copy_text || "");
            chip.setAttribute("title", health.copy_text || "");
        });
    };

    const visibleItems = function () {
        const jobs = Array.from(jobsById.values()).filter(function (item) {
            if (dismissedIds.has(item.id)) {
                return false;
            }

            return !failedOnly || contracts.isFailedStatus(item.status);
        });
        return jobs.concat(messages);
    };

    const itemUrl = function (item) {
        return item && typeof item.url === "string" && item.url !== "" ? item.url : "";
    };

    const clearDismissTimer = function (id) {
        const timer = dismissTimers.get(id);
        if (timer) {
            window.clearTimeout(timer);
            dismissTimers.delete(id);
        }
    };

    const scheduleDismiss = function (id) {
        if (dismissTimers.has(id)) {
            return;
        }

        const timer = window.setTimeout(function () {
            dismissTimers.delete(id);
            jobsById.delete(id);
            trackedIds.delete(id);
            writeStorage();
            render();
            stopIfIdle();
        }, DISMISS_MS);

        dismissTimers.set(id, timer);
    };

    const markDismissed = function (id) {
        clearDismissTimer(id);
        jobsById.delete(id);
        trackedIds.delete(id);
        dismissedIds.add(id);
        writeStorage();
        writeDismissed();
        render();
    };

    const actionsFor = function (item) {
        const actions = item && item.actions && typeof item.actions === "object" ? item.actions : {};
        return {
            cancel: actions.cancel === true,
            force_start: actions.force_start === true,
            dismiss: actions.dismiss === true || (isTerminal(item.status) && item.type !== "message"),
        };
    };

    const svgIcon = function (pathD) {
        const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
        svg.setAttribute("viewBox", "0 0 16 16");
        svg.setAttribute("width", "12");
        svg.setAttribute("height", "12");
        svg.setAttribute("aria-hidden", "true");
        const path = document.createElementNS("http://www.w3.org/2000/svg", "path");
        path.setAttribute("d", pathD);
        path.setAttribute("fill", "none");
        path.setAttribute("stroke", "currentColor");
        path.setAttribute("stroke-width", "1.4");
        path.setAttribute("stroke-linecap", "round");
        path.setAttribute("stroke-linejoin", "round");
        svg.appendChild(path);
        return svg;
    };

    const runAction = async function (item, kind, button) {
        if (!item || !item.id || actionBusy.has(item.id)) {
            return;
        }

        actionBusy.add(item.id);
        if (button) {
            button.disabled = true;
        }

        try {
            if (kind === "dismiss") {
                if (item.type === "coolify.deployment") {
                    markDismissed(item.id);
                    return;
                }
                await fetchJson(destroyBase + "/" + encodeURIComponent(item.id), { method: "DELETE" });
                markDismissed(item.id);
                return;
            }

            let url = "";
            if (item.deployment_id) {
                url = (kind === "force_start" ? deployForceBase : deployCancelBase)
                    + "/" + encodeURIComponent(String(item.deployment_id))
                    + "/" + (kind === "force_start" ? "force-start" : "cancel");
            } else if (item.coolify_deployment_uuid) {
                url = (kind === "force_start" ? coolifyForceBase : coolifyCancelBase)
                    + "/" + encodeURIComponent(String(item.coolify_deployment_uuid))
                    + "/" + (kind === "force_start" ? "force-start" : "cancel");
            } else {
                throw new Error(copy("request-failed", "Request failed."));
            }

            const payload = await fetchJson(url, { method: "POST", body: "{}" });
            // Cancelling or promoting a row reorders the line for everyone behind it.
            applyQueuePayload(payload);
            if (payload && payload.deployment) {
                if (kind === "cancel") {
                    markDismissed(item.id);
                }
                // Force start repoints the same row at the instant-started deploy,
                // so say it started instead of leaving the operator to guess.
                if (kind === "force_start") {
                    showMessage(payload.message || copy("force-started", "Deploy force-started."), "info");
                }
                upsertJob(payload.deployment);
            } else {
                await poll();
            }
        } catch (error) {
            showMessage(error && error.message ? error.message : copy("request-failed", "Request failed."), "error");
        } finally {
            actionBusy.delete(item.id);
            render();
        }
    };

    const titleTextFor = function (item) {
        if (item && typeof item.title === "string" && item.title !== "") {
            return item.title;
        }

        return copy("title", "Background tasks");
    };

    // "manuel · kuyrukta · sırada 4 / 22": what the work is doing, where it stands,
    // and how long the line ahead of it is. The kind of work ("Coolify deploy ·
    // beyazlar") lives in the title. Every part arrives already translated.
    const metaTextFor = function (item) {
        const parts = [];
        const detail = typeof item.detail === "string" && item.detail !== ""
            ? item.detail
            : (typeof item.message === "string" ? item.message : "");

        if (detail !== "") {
            parts.push(detail);
        }

        if (item.type !== "message") {
            const status = typeof item.status_label === "string" && item.status_label !== ""
                ? item.status_label
                : statusLabel(item.status);
            if (status !== "" && parts[parts.length - 1] !== status) {
                parts.push(status);
            }
        }

        if (typeof item.queue_label === "string" && item.queue_label !== "") {
            parts.push(item.queue_label);
        }

        return parts.join(" · ");
    };

    const createRow = function (item) {
        const li = document.createElement("li");
        li.className = "ops-jobs-item";
        li.setAttribute("data-job-id", contracts.jobRowKey(item));

        const head = document.createElement("div");
        head.className = "ops-jobs-item-head";

        const actionsEl = document.createElement("div");
        actionsEl.className = "ops-jobs-item-actions";

        const forceBtn = document.createElement("button");
        forceBtn.type = "button";
        forceBtn.className = "ops-jobs-item-btn is-force";
        forceBtn.hidden = true;
        forceBtn.appendChild(svgIcon("M4 3.5v9l9-4.5z"));

        const dismissBtn = document.createElement("button");
        dismissBtn.type = "button";
        dismissBtn.className = "ops-jobs-item-btn is-dismiss";
        dismissBtn.hidden = true;
        dismissBtn.appendChild(svgIcon("M4 4l8 8M12 4l-8 8"));

        actionsEl.appendChild(forceBtn);
        actionsEl.appendChild(dismissBtn);
        head.appendChild(actionsEl);

        const meta = document.createElement("span");
        meta.className = "ops-jobs-meta";

        li.appendChild(head);
        li.appendChild(meta);

        const state = {
            item: item,
            el: li,
            head: head,
            actionsEl: actionsEl,
            titleEl: null,
            titleIsLink: null,
            titleText: null,
            href: null,
            meta: meta,
            metaText: null,
            forceBtn: forceBtn,
            dismissBtn: dismissBtn,
            dismissLabel: null,
            statusClass: null,
            bar: null,
            fill: null,
            barClass: null,
            barWidth: null,
        };

        // Listeners bind once and read the freshest payload off the row state, so
        // a poll can refresh a row without replacing the button under the cursor.
        forceBtn.addEventListener("click", function (event) {
            event.preventDefault();
            event.stopPropagation();
            runAction(state.item, "force_start", forceBtn);
        });

        dismissBtn.addEventListener("click", function (event) {
            event.preventDefault();
            event.stopPropagation();
            runAction(state.item, actionsFor(state.item).cancel ? "cancel" : "dismiss", dismissBtn);
        });

        const forceLabel = copy("force-start", "Force start");
        forceBtn.setAttribute("aria-label", forceLabel);
        forceBtn.title = forceLabel;

        return state;
    };

    const patchProgress = function (state, item) {
        if (!isActive(item.status)) {
            if (state.bar) {
                state.bar.remove();
                state.bar = null;
                state.fill = null;
                state.barClass = null;
                state.barWidth = null;
            }

            return;
        }

        // Only work Coolify is actually building may animate. A queued item gets an
        // inert rail so the row keeps its rhythm without claiming progress it does
        // not have.
        const waiting = item.status === "queued";
        const indeterminate = !waiting && (item.indeterminate === true || item.progress == null);

        if (!state.bar) {
            const bar = document.createElement("span");
            bar.setAttribute("role", "progressbar");
            bar.setAttribute("aria-valuemin", "0");
            bar.setAttribute("aria-valuemax", "100");
            const fill = document.createElement("span");
            bar.appendChild(fill);
            state.el.appendChild(bar);
            state.bar = bar;
            state.fill = fill;
            state.barClass = null;
            state.barWidth = null;
        }

        const barClass = "ops-jobs-progress"
            + (indeterminate ? " is-indeterminate" : "")
            + (waiting ? " is-waiting" : "");
        // Rewriting the class would restart the indeterminate animation mid-build.
        if (state.barClass !== barClass) {
            state.bar.className = barClass;
            state.barClass = barClass;
        }

        if (indeterminate) {
            state.bar.removeAttribute("aria-valuenow");
            state.bar.setAttribute("aria-valuetext", statusLabel(item.status));
            if (state.barWidth !== null) {
                state.fill.style.removeProperty("width");
                state.barWidth = null;
            }
        } else {
            const value = waiting ? 0 : Math.max(0, Math.min(100, Number(item.progress) || 0));
            state.bar.setAttribute("aria-valuenow", String(value));
            if (waiting) {
                state.bar.setAttribute("aria-valuetext", statusLabel(item.status));
            } else {
                state.bar.removeAttribute("aria-valuetext");
            }

            const width = value + "%";
            if (state.barWidth !== width) {
                state.fill.style.width = width;
                state.barWidth = width;
            }
        }
    };

    const patchRow = function (state, item) {
        state.item = item;

        const statusClass = "ops-jobs-item is-" + (item.status || "completed");
        if (state.statusClass !== statusClass) {
            state.el.className = statusClass;
            state.statusClass = statusClass;
        }

        const href = itemUrl(item);
        const wantLink = href !== "";
        if (state.titleEl === null || state.titleIsLink !== wantLink) {
            const titleEl = document.createElement(wantLink ? "a" : "strong");
            if (wantLink) {
                titleEl.className = "ops-jobs-link";
            }
            if (state.titleEl) {
                state.head.replaceChild(titleEl, state.titleEl);
            } else {
                state.head.insertBefore(titleEl, state.actionsEl);
            }
            state.titleEl = titleEl;
            state.titleIsLink = wantLink;
            state.titleText = null;
            state.href = null;
        }

        if (wantLink && state.href !== href) {
            state.titleEl.setAttribute("href", href);
            state.href = href;
        }

        const titleText = titleTextFor(item);
        if (state.titleText !== titleText) {
            state.titleEl.textContent = titleText;
            state.titleText = titleText;
        }

        const metaText = metaTextFor(item);
        if (state.metaText !== metaText) {
            state.meta.textContent = metaText;
            state.metaText = metaText;
        }

        const actions = actionsFor(item);
        const busy = actionBusy.has(item.id);

        state.forceBtn.hidden = !actions.force_start;
        state.forceBtn.disabled = busy;

        const showDismiss = actions.cancel || actions.dismiss;
        state.dismissBtn.hidden = !showDismiss;
        state.dismissBtn.disabled = busy;
        if (showDismiss) {
            const label = actions.cancel ? copy("stop", "Stop deploy") : copy("dismiss", "Dismiss");
            if (state.dismissLabel !== label) {
                state.dismissBtn.setAttribute("aria-label", label);
                state.dismissBtn.title = label;
                state.dismissLabel = label;
            }
        }

        patchProgress(state, item);
    };

    const clearRows = function () {
        rowStates.forEach(function (state) {
            state.el.remove();
        });
        rowStates.clear();
    };

    const render = function () {
        const items = visibleItems();
        const active = items.filter(function (item) {
            return isActive(item.status);
        }).length;

        // Failed-only with nothing to show must keep the panel: hiding it
        // would also hide the toggle that turns the filter off.
        if (items.length === 0 && !failedOnly) {
            clearRows();
            root.hidden = true;
            return;
        }

        if (dismissed && active === 0 && messages.length === 0 && !failedOnly) {
            clearRows();
            root.hidden = true;
            return;
        }

        dismissed = false;
        root.hidden = false;
        root.classList.toggle("is-collapsed", collapsed);
        if (toggleBtn) {
            toggleBtn.setAttribute("aria-expanded", collapsed ? "false" : "true");
        }
        if (summaryEl) {
            summaryEl.textContent = copy("title", "Background tasks");
        }
        if (queueEl) {
            // One build per server means the header has to say how deep the line is,
            // otherwise a 23-site bulk deploy looks like one slow deploy.
            queueEl.hidden = queueLabel === "";
            queueEl.textContent = queueLabel;
        }
        if (countEl) {
            const badge = failedOnly
                ? items.filter(function (item) {
                    return contracts.isFailedStatus(item.status);
                }).length
                : active;
            countEl.hidden = badge === 0;
            countEl.textContent = String(badge);
        }
        if (bodyEl) {
            bodyEl.hidden = collapsed;
        }
        if (!listEl) {
            return;
        }

        // A poll every 1.5s must not rebuild the list: a row replaced under the
        // pointer eats the click on its own cancel/dismiss button. Patch what
        // changed, leave the rest of the DOM — and its focus — alone.
        const focused = document.activeElement;
        const hadFocus = focused !== null && listEl.contains(focused);

        const plan = contracts.diffJobRows(Array.from(rowStates.keys()), items);
        let index = 0;

        items.forEach(function (item) {
            const id = contracts.jobRowKey(item);
            if (id === null) {
                return;
            }

            let state = rowStates.get(id);
            if (!state) {
                state = createRow(item);
                rowStates.set(id, state);
            }

            patchRow(state, item);

            const atIndex = listEl.children[index];
            if (atIndex !== state.el) {
                listEl.insertBefore(state.el, atIndex || null);
            }
            index += 1;
        });

        plan.remove.forEach(function (id) {
            const state = rowStates.get(id);
            if (state) {
                state.el.remove();
            }
            rowStates.delete(id);
        });

        if (hadFocus && document.activeElement !== focused && focused.isConnected) {
            focused.focus();
        }
    };

    const upsertJob = function (job) {
        if (!job || !job.id) {
            return;
        }

        if (dismissedIds.has(job.id)) {
            return;
        }

        const previous = jobsById.get(job.id);
        jobsById.set(job.id, job);
        if (job.type !== "coolify.deployment") {
            trackedIds.add(job.id);
            writeStorage();
        }

        // Each applier guards on its own job type, so gate only on "just finished".
        if (job.status === "completed" && (!previous || previous.status !== "completed")) {
            applyLiveResults(job);
            applyAppHealthResults(job);
            applyPublishResults(job);
        }

        if (isActive(job.status)) {
            clearDismissTimer(job.id);
        } else if (isTerminal(job.status) && (!previous || previous.status !== job.status)) {
            scheduleDismiss(job.id);
        }

        render();
    };

    // The server counts the queue and translates the line; the widget only shows it.
    const applyQueuePayload = function (payload) {
        if (!payload || !payload.queue || typeof payload.queue !== "object") {
            return;
        }

        queueLabel = typeof payload.queue.label === "string" ? payload.queue.label : "";
    };

    const pruneAbsentDeployments = function (payloadDeployments) {
        const seen = new Set();
        (payloadDeployments || []).forEach(function (job) {
            if (job && job.id) {
                seen.add(job.id);
            }
        });

        Array.from(jobsById.values()).forEach(function (job) {
            if (job.type !== "coolify.deployment") {
                return;
            }
            if (seen.has(job.id)) {
                return;
            }
            clearDismissTimer(job.id);
            jobsById.delete(job.id);
        });
    };

    const stopIfIdle = function () {
        /* Keep polling so Coolify deployments stay visible after bulk jobs finish. */
    };

    const poll = async function () {
        if (!canWrite) {
            return;
        }

        try {
            const payload = await fetchJson(contracts.jobsIndexUrl(indexUrl, failedOnly));
            applyQueuePayload(payload);
            if (payload && Array.isArray(payload.jobs)) {
                payload.jobs.forEach(upsertJob);
            }
            if (payload && Array.isArray(payload.deployments)) {
                payload.deployments.forEach(upsertJob);
                pruneAbsentDeployments(payload.deployments);
            } else {
                pruneAbsentDeployments([]);
            }

            const ids = Array.from(trackedIds);
            for (let i = 0; i < ids.length; i += 1) {
                const current = jobsById.get(ids[i]);
                if (current && (current.type === "coolify.deployment" || !isActive(current.status))) {
                    continue;
                }
                const shown = await fetchJson(showBase + "/" + encodeURIComponent(ids[i]));
                if (shown && shown.job) {
                    upsertJob(shown.job);
                }
            }
        } catch (error) {
            /* Keep the last known job list when polling fails. */
        }

        stopIfIdle();
    };

    /* What the operator would notice changing. Anything else is not worth a request. */
    const stateSignature = function () {
        return contracts.jobStateSignature(jobsById);
    };

    const resetBackoff = function () {
        pollTier = 0;
        unchangedPolls = 0;
    };

    const advanceBackoff = function () {
        const next = contracts.advanceBackoff(
            {
                lastSignature: lastSignature,
                pollTier: pollTier,
                unchangedPolls: unchangedPolls,
            },
            stateSignature(),
            {
                slowAfter: POLL_SLOW_AFTER,
                tierCount: POLL_TIERS.length,
            }
        );
        lastSignature = next.lastSignature;
        pollTier = next.pollTier;
        unchangedPolls = next.unchangedPolls;
    };

    const clearPollTimer = function () {
        if (pollTimer) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
    };

    /* A chained timeout, not setInterval: the gap has to be able to change. */
    const schedulePoll = function () {
        clearPollTimer();
        if (!contracts.shouldSchedulePoll(canWrite, document)) {
            return;
        }

        pollTimer = window.setTimeout(function () {
            pollTimer = null;
            runPoll();
        }, POLL_TIERS[pollTier]);
    };

    const runPoll = async function () {
        if (!canWrite || polling) {
            return;
        }

        polling = true;
        try {
            await poll();
            advanceBackoff();
        } finally {
            polling = false;
            schedulePoll();
        }
    };

    const startPoll = function () {
        if (!canWrite) {
            return;
        }

        // Whatever brought us here is news, so read now and read often again.
        resetBackoff();
        clearPollTimer();
        if (contracts.pageIsHidden(document)) {
            return;
        }

        runPoll();
    };

    const track = function (job) {
        dismissed = false;
        collapsed = collapsed && onSmallScreen();
        if (job && job.id) {
            dismissedIds.delete(job.id);
            writeDismissed();
        }
        upsertJob(job);
        startPoll();
    };

    const showMessage = function (message, type) {
        const text = String(message || "").trim();
        if (!text) {
            return;
        }

        dismissed = false;
        collapsed = false;
        const id = "msg-" + String(++messageSeq);
        const item = {
            id: id,
            type: "message",
            title: copy("title", "Background tasks"),
            status: type === "error" ? "failed" : (type === "warning" ? "running" : "completed"),
            progress: 100,
            message: text,
            actions: { dismiss: true, cancel: false, force_start: false },
        };
        messages = messages.filter(function (entry) {
            return entry.message !== text;
        }).concat([item]);
        render();
        window.setTimeout(function () {
            messages = messages.filter(function (entry) {
                return entry.id !== id;
            });
            render();
        }, type === "error" ? DISMISS_MS : 8000);
    };

    if (minimizeBtn) {
        minimizeBtn.addEventListener("click", function () {
            collapsed = !collapsed;
            render();
        });
    }

    if (toggleBtn) {
        toggleBtn.addEventListener("click", function () {
            collapsed = !collapsed;
            render();
        });
    }

    const syncFailedButton = function () {
        if (!failedBtn) {
            return;
        }

        failedBtn.setAttribute("aria-pressed", failedOnly ? "true" : "false");
        failedBtn.classList.toggle("is-on", failedOnly);
    };

    if (failedBtn) {
        failedBtn.addEventListener("click", function (event) {
            event.preventDefault();
            event.stopPropagation();
            failedOnly = !failedOnly;
            try {
                if (failedOnly) {
                    sessionStorage.setItem(FAILED_KEY, "1");
                } else {
                    sessionStorage.removeItem(FAILED_KEY);
                }
            } catch (error) {
                /* sessionStorage can be unavailable */
            }
            dismissed = false;
            syncFailedButton();
            render();
            startPoll();
        });
    }

    if (closeBtn) {
        closeBtn.addEventListener("click", function () {
            dismissed = true;
            messages = [];
            Array.from(jobsById.values()).forEach(function (job) {
                if (!isActive(job.status)) {
                    clearDismissTimer(job.id);
                    jobsById.delete(job.id);
                    trackedIds.delete(job.id);
                    dismissedIds.add(job.id);
                }
            });
            writeStorage();
            writeDismissed();
            render();
            if (Array.from(jobsById.values()).every(function (job) { return !isActive(job.status); })) {
                root.hidden = true;
            }
        });
    }

    // A background tab must cost Coolify nothing; coming back is worth exactly one
    // catch-up read, then the interval the wait had already earned.
    document.addEventListener("visibilitychange", function () {
        clearPollTimer();
        if (contracts.pageIsHidden(document)) {
            return;
        }

        runPoll();
    });

    readStorage().forEach(function (id) {
        trackedIds.add(id);
    });
    readDismissed().forEach(function (id) {
        dismissedIds.add(id);
    });
    try {
        failedOnly = sessionStorage.getItem(FAILED_KEY) === "1";
    } catch (error) {
        failedOnly = false;
    }
    syncFailedButton();
    if (canWrite) {
        startPoll();
    }

    window.PlaneJobs = { track: track, showMessage: showMessage };

    // A form that reloads the page after success (data-reload-on-success) leaves its
    // message here so the operator still sees whether the action worked.
    try {
        const stashed = sessionStorage.getItem("ops.flash");
        if (stashed) {
            sessionStorage.removeItem("ops.flash");
            const flash = JSON.parse(stashed);
            if (flash && flash.message) {
                showMessage(flash.message, flash.type || "status");
            }
        }
    } catch (error) {
        /* sessionStorage can be unavailable or hold junk */
    }
})();
