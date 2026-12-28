/* Synced from codron-co/deamon public/js/admin/ui-shell.js @ 0726e148d by tools/sync-deamon-ui.mjs. Do not edit here. */
/*!
 * Deamon admin app shell: sidebar, header, TopNav, dropdowns, tooltips, theme, ⌘K.
 * Vanilla port of the Shadcn Admin sidebar + header behaviour
 * (https://github.com/satnaing/shadcn-admin @ de00d9a, MIT License, Copyright (c) 2024 Sat Naing).
 * Replaces the former sidebar.js / commerce-shell.js.
 */
(() => {
    'use strict';

    const root = document.documentElement;
    const shell = document.querySelector('[data-admin-shell]');
    const sidebar = document.querySelector('[data-admin-sidebar]');
    const overlay = document.querySelector('[data-sidebar-backdrop]');
    const header = document.querySelector('[data-ui-header]');
    const main = document.getElementById('admin-content');
    const mobileQuery = window.matchMedia('(max-width: 767px)');
    const STORAGE_KEY = 'deamon-admin-sidebar-collapsed';
    const COOKIE_MAX_AGE = 60 * 60 * 24 * 7;
    const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])';

    if (!shell) {
        return;
    }

    const isMobile = () => mobileQuery.matches;
    const isCollapsed = () => !!sidebar && sidebar.dataset.state === 'collapsed' && !isMobile();
    const isMac = () => /Mac|iPhone|iPod|iPad/i.test(navigator.platform || navigator.userAgent || '');
    const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    // Rich-text editors (CKEditor, any contenteditable) own their shortcuts: ⌘/Ctrl+K = link, ⌘/Ctrl+B = bold.
    const RICH_EDITOR = '[contenteditable]:not([contenteditable="false"]), .ck-editor, .ck.ck-reset_all, .ck-balloon-panel, [data-ck]';
    const isInRichEditor = (target) => target instanceof Element
        && ((target instanceof HTMLElement && target.isContentEditable) || target.closest(RICH_EDITOR) !== null);

    const readStoredCollapsed = () => {
        try {
            return localStorage.getItem(STORAGE_KEY) === '1';
        } catch (error) {
            return false;
        }
    };

    const writeStoredCollapsed = (collapsed) => {
        try {
            localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0');
        } catch (error) {
            // Ignore storage errors.
        }
        document.cookie = `sidebar_state=${collapsed ? 'false' : 'true'}; path=/; max-age=${COOKIE_MAX_AGE}; samesite=lax`;
    };

    /* ------------------------------------------------------------ tooltip */

    const tooltip = document.createElement('div');
    tooltip.className = 'shell-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.id = 'shell-tooltip';
    tooltip.hidden = true;
    const tooltipText = document.createElement('span');
    const tooltipArrow = document.createElement('span');
    tooltipArrow.className = 'shell-tooltip__arrow';
    tooltip.append(tooltipText, tooltipArrow);
    document.body.appendChild(tooltip);
    let tooltipTarget = null;

    const hideTooltip = () => {
        tooltipTarget = null;
        tooltip.hidden = true;
    };

    const showTooltip = (target) => {
        const text = target.getAttribute('data-ui-tooltip');
        if (!text) {
            return;
        }
        const side = target.getAttribute('data-ui-tooltip-side') || 'right';
        tooltipTarget = target;
        tooltipText.textContent = text;
        tooltip.dataset.side = side;
        tooltip.hidden = false;
        // restart the enter animation
        tooltip.style.animation = 'none';
        void tooltip.offsetWidth;
        tooltip.style.animation = '';

        const rect = target.getBoundingClientRect();
        const tipRect = tooltip.getBoundingClientRect();
        let left;
        let top;
        if (side === 'bottom') {
            left = rect.left + rect.width / 2 - tipRect.width / 2;
            top = rect.bottom + 10;
        } else {
            left = rect.right + 10;
            top = rect.top + rect.height / 2 - tipRect.height / 2;
        }
        left = Math.max(8, Math.min(left, window.innerWidth - tipRect.width - 8));
        top = Math.max(8, Math.min(top, window.innerHeight - tipRect.height - 8));
        tooltip.style.left = `${Math.round(left)}px`;
        tooltip.style.top = `${Math.round(top)}px`;
    };

    const tooltipAllowed = (target) => {
        if (target.hasAttribute('data-ui-tooltip-always')) {
            return !isMobile() || target.closest('[data-ui-header]') !== null;
        }

        return isCollapsed() && sidebar && sidebar.contains(target);
    };

    const tooltipFor = (node) => (node instanceof Element ? node.closest('[data-ui-tooltip]') : null);

    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') {
            return;
        }
        const target = tooltipFor(event.target);
        if (!target || target === tooltipTarget) {
            return;
        }
        if (target.getAttribute('aria-expanded') === 'true' || !tooltipAllowed(target)) {
            hideTooltip();

            return;
        }
        showTooltip(target);
    });

    document.addEventListener('pointerout', (event) => {
        if (!tooltipTarget) {
            return;
        }
        const next = event.relatedTarget;
        if (next instanceof Node && tooltipTarget.contains(next)) {
            return;
        }
        if (tooltipFor(event.target) === tooltipTarget) {
            hideTooltip();
        }
    });

    document.addEventListener('focusin', (event) => {
        const target = tooltipFor(event.target);
        if (target && target.matches(':focus-visible') && tooltipAllowed(target)) {
            showTooltip(target);
        } else if (tooltipTarget) {
            hideTooltip();
        }
    });

    document.addEventListener('focusout', () => hideTooltip());
    document.addEventListener('pointerdown', () => hideTooltip(), true);
    window.addEventListener('scroll', () => hideTooltip(), true);

    /* ------------------------------------------------------------ dropdown menus */

    let openMenu = null; // { trigger, content, options }

    const menuItems = (content) => [...content.querySelectorAll('.shell-dropdown__item')]
        .filter((item) => !item.disabled && item.offsetParent !== null);

    const positionMenu = (menu) => {
        const { trigger, content, options } = menu;
        const rect = trigger.getBoundingClientRect();
        const mobile = isMobile();
        const side = (mobile && options.mobileSide) || options.side || 'bottom';
        const align = options.align || 'start';
        const offset = options.offset ?? 4;

        content.style.minWidth = options.matchWidth ? `${Math.max(224, Math.round(rect.width))}px` : '';
        content.style.maxHeight = '';
        content.style.removeProperty('--ui-dropdown-available-height');
        // Layout size, not getBoundingClientRect(): the open animation scales the menu, and a
        // scaled (smaller) height made the clamp below too tight, so menus showed a scrollbar.
        const box = { width: content.offsetWidth, height: content.offsetHeight };
        let left;
        let top;

        if (side === 'right') {
            left = rect.right + offset;
            top = align === 'end' ? rect.bottom - box.height : rect.top;
            if (left + box.width > window.innerWidth - 8) {
                left = Math.max(8, rect.left - offset - box.width);
            }
            content.style.setProperty('--ui-slide-x', '-8px');
            content.style.setProperty('--ui-slide-y', '0px');
        } else {
            top = rect.bottom + offset;
            left = align === 'end' ? rect.right - box.width : rect.left;
            if (top + box.height > window.innerHeight - 8 && rect.top - offset - box.height > 8) {
                top = rect.top - offset - box.height;
                content.style.setProperty('--ui-slide-y', '8px');
            } else {
                content.style.setProperty('--ui-slide-y', '-8px');
            }
            content.style.setProperty('--ui-slide-x', '0px');
        }

        left = Math.max(8, Math.min(left, window.innerWidth - box.width - 8));
        top = Math.max(8, Math.min(top, window.innerHeight - box.height - 8));
        content.style.left = `${Math.round(left)}px`;
        content.style.top = `${Math.round(top)}px`;
        content.style.setProperty('--ui-dropdown-available-height', `${Math.max(120, Math.min(box.height, window.innerHeight - 16), window.innerHeight - top - 8)}px`);
    };

    const closeMenu = ({ restoreFocus = false } = {}) => {
        if (!openMenu) {
            return;
        }
        const { trigger, content, options } = openMenu;
        openMenu = null;
        trigger.setAttribute('aria-expanded', 'false');
        if (trigger.dataset.state === 'open' && trigger.closest('.shell-collapsible') === null) {
            delete trigger.dataset.state;
        }

        const finish = () => {
            content.hidden = true;
            content.removeAttribute('data-state');
            if (options.onClose) {
                options.onClose();
            }
        };

        if (reduceMotion()) {
            finish();
        } else {
            content.dataset.state = 'closed';
            let done = false;
            const end = () => {
                if (done) {
                    return;
                }
                done = true;
                if (content.dataset.state === 'closed') {
                    finish();
                }
            };
            content.addEventListener('animationend', end, { once: true });
            window.setTimeout(end, 180);
        }

        if (restoreFocus) {
            trigger.focus({ preventScroll: true });
        }
    };

    const openMenuFor = (trigger, content, options = {}, focusFirst = false) => {
        if (openMenu && openMenu.content === content) {
            closeMenu();

            return;
        }
        closeMenu();
        hideTooltip();

        content.hidden = false;
        content.dataset.state = 'open';
        trigger.setAttribute('aria-expanded', 'true');
        openMenu = { trigger, content, options };
        positionMenu(openMenu);

        if (options.onOpen) {
            options.onOpen();
        }

        if (focusFirst) {
            const items = menuItems(content);
            const checked = items.find((item) => item.getAttribute('aria-checked') === 'true');
            (checked || items[0])?.focus({ preventScroll: true });
        }
    };

    // Portal every menu to <body> so no transformed / contained ancestor clips or offsets it.
    const contentFor = (trigger) => {
        const wrapper = trigger.closest('[data-ui-dropdown]');

        return wrapper ? (wrapper.uiDropdownContent || wrapper.querySelector('[data-ui-dropdown-content]')) : null;
    };

    document.querySelectorAll('[data-ui-dropdown]').forEach((wrapper) => {
        const content = wrapper.querySelector('[data-ui-dropdown-content]');
        if (content) {
            wrapper.uiDropdownContent = content;
            document.body.appendChild(content);
        }
    });

    const optionsFromTrigger = (trigger) => ({
        side: trigger.getAttribute('data-ui-dropdown-side') || 'bottom',
        mobileSide: trigger.getAttribute('data-ui-dropdown-mobile-side') || null,
        align: trigger.getAttribute('data-ui-dropdown-align') || 'start',
        matchWidth: trigger.hasAttribute('data-ui-dropdown-match-width'),
    });

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-ui-dropdown-trigger]') : null;
        if (!trigger) {
            return;
        }
        const content = contentFor(trigger);
        if (!content) {
            return;
        }
        event.preventDefault();
        // keyboard activation (detail === 0) focuses the first item, like Radix
        openMenuFor(trigger, content, optionsFromTrigger(trigger), event.detail === 0);
    });

    document.addEventListener('pointerdown', (event) => {
        if (!openMenu) {
            return;
        }
        const target = event.target;
        if (target instanceof Node && (openMenu.content.contains(target) || openMenu.trigger.contains(target))) {
            return;
        }
        closeMenu();
    });

    document.addEventListener('keydown', (event) => {
        if (!openMenu) {
            const trigger = event.target instanceof Element ? event.target.closest('[data-ui-dropdown-trigger]') : null;
            if (trigger && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
                const content = contentFor(trigger);
                if (content) {
                    event.preventDefault();
                    openMenuFor(trigger, content, optionsFromTrigger(trigger), true);
                }
            }

            return;
        }

        const { content } = openMenu;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            closeMenu({ restoreFocus: true });

            return;
        }
        if (event.key === 'Tab') {
            closeMenu();

            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Home' || event.key === 'End') {
            const items = menuItems(content);
            if (items.length === 0) {
                return;
            }
            event.preventDefault();
            const index = items.indexOf(document.activeElement);
            let next = 0;
            if (event.key === 'ArrowDown') {
                next = index < 0 ? 0 : (index + 1) % items.length;
            } else if (event.key === 'ArrowUp') {
                next = index < 0 ? items.length - 1 : (index - 1 + items.length) % items.length;
            } else if (event.key === 'End') {
                next = items.length - 1;
            }
            items[next].focus({ preventScroll: true });
        }
    }, true);

    window.addEventListener('resize', () => {
        if (openMenu) {
            positionMenu(openMenu);
        }
    });

    window.addEventListener('scroll', (event) => {
        if (openMenu && !(event.target instanceof Node && openMenu.content.contains(event.target))) {
            positionMenu(openMenu);
        }
    }, true);

    document.addEventListener('mouseover', (event) => {
        if (!openMenu) {
            return;
        }
        const item = event.target instanceof Element ? event.target.closest('.shell-dropdown__item') : null;
        if (item && openMenu.content.contains(item)) {
            item.focus({ preventScroll: true });
        }
    });

    /* ------------------------------------------------------------ sidebar: collapse + mobile sheet */

    const triggers = [...document.querySelectorAll('[data-sidebar-toggle]')];

    const syncTriggerState = () => {
        const expanded = isMobile()
            ? sidebar?.dataset.mobileOpen === 'true'
            : sidebar?.dataset.state !== 'collapsed';
        triggers.forEach((trigger) => trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false'));
    };

    const setCollapsed = (collapsed) => {
        if (!sidebar) {
            return;
        }
        sidebar.dataset.state = collapsed ? 'collapsed' : 'expanded';
        sidebar.dataset.collapsible = collapsed ? 'icon' : '';
        writeStoredCollapsed(collapsed);
        hideTooltip();
        closeMenu();
        syncTriggerState();
    };

    let lastFocusBeforeSheet = null;

    const openSheet = () => {
        if (!sidebar) {
            return;
        }
        lastFocusBeforeSheet = document.activeElement;
        sidebar.dataset.mobileOpen = 'true';
        document.body.classList.add('shell-scroll-locked');
        if (overlay) {
            overlay.hidden = false;
            void overlay.offsetWidth;
            overlay.dataset.open = 'true';
        }
        syncTriggerState();
        window.setTimeout(() => {
            sidebar.querySelector('.shell-sidebar__inner')?.querySelector(FOCUSABLE)?.focus({ preventScroll: true });
        }, 50);
    };

    const closeSheet = ({ restoreFocus = true } = {}) => {
        if (!sidebar || sidebar.dataset.mobileOpen !== 'true') {
            return;
        }
        delete sidebar.dataset.mobileOpen;
        document.body.classList.remove('shell-scroll-locked');
        if (overlay) {
            delete overlay.dataset.open;
            window.setTimeout(() => {
                if (sidebar.dataset.mobileOpen !== 'true') {
                    overlay.hidden = true;
                }
            }, reduceMotion() ? 0 : 300);
        }
        closeMenu();
        syncTriggerState();
        if (restoreFocus && lastFocusBeforeSheet instanceof HTMLElement) {
            lastFocusBeforeSheet.focus({ preventScroll: true });
        }
    };

    const toggleSidebar = () => {
        if (isMobile()) {
            if (sidebar?.dataset.mobileOpen === 'true') {
                closeSheet();
            } else {
                openSheet();
            }

            return;
        }
        setCollapsed(sidebar?.dataset.state !== 'collapsed');
    };

    triggers.forEach((trigger) => trigger.addEventListener('click', toggleSidebar));
    document.querySelectorAll('[data-sidebar-rail]').forEach((rail) => rail.addEventListener('click', toggleSidebar));
    overlay?.addEventListener('click', () => closeSheet());

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'b') {
            if (isInRichEditor(event.target)) {
                return;
            }
            event.preventDefault();
            toggleSidebar();

            return;
        }

        if (event.key === 'Escape' && sidebar?.dataset.mobileOpen === 'true' && !openMenu) {
            closeSheet();
        }

        // focus trap inside the open sheet
        if (event.key === 'Tab' && sidebar?.dataset.mobileOpen === 'true' && !openMenu) {
            const focusables = [...sidebar.querySelectorAll(FOCUSABLE)].filter((node) => node.offsetParent !== null);
            if (focusables.length === 0) {
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            } else if (!sidebar.contains(document.activeElement)) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    sidebar?.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (link && isMobile()) {
            closeSheet({ restoreFocus: false });
        }
    });

    const onBreakpointChange = () => {
        if (!sidebar) {
            return;
        }
        hideTooltip();
        closeMenu();
        if (isMobile()) {
            sidebar.dataset.state = 'expanded';
            sidebar.dataset.collapsible = '';
        } else {
            closeSheet({ restoreFocus: false });
            const collapsed = readStoredCollapsed();
            sidebar.dataset.state = collapsed ? 'collapsed' : 'expanded';
            sidebar.dataset.collapsible = collapsed ? 'icon' : '';
        }
        syncTriggerState();
    };

    // On load the menu keeps the scroll position the previous page left (sidebar.blade.php). If the
    // active item is not fully visible it is brought near the middle (no smooth scroll). Either way the
    // scroll position is moved onto a row edge, so no menu row is cut in half under the sidebar header.
    const sidebarContent = sidebar?.querySelector('[data-sidebar-content]');
    const activeSidebarItem = sidebarContent?.querySelector('[data-active="true"]');
    if (sidebarContent && sidebarContent.scrollHeight > sidebarContent.clientHeight) {
        const contentRect = sidebarContent.getBoundingClientRect();
        const toContent = (element) => element.getBoundingClientRect().top - contentRect.top + sidebarContent.scrollTop;
        const viewHeight = sidebarContent.clientHeight;
        const maxScroll = sidebarContent.scrollHeight - viewHeight;
        let target = sidebarContent.scrollTop;
        let itemTop = null;
        let itemBottom = null;
        if (activeSidebarItem && activeSidebarItem.offsetParent !== null) {
            itemTop = toContent(activeSidebarItem);
            itemBottom = itemTop + activeSidebarItem.getBoundingClientRect().height;
            if (itemTop < target || itemBottom > target + viewHeight) {
                target = itemTop - (viewHeight - (itemBottom - itemTop)) / 2;
            }
        }
        target = Math.max(0, Math.min(maxScroll, target));
        const rowTops = Array.from(
            sidebarContent.querySelectorAll('.shell-sidebar__group-label, .shell-menu__button, .shell-menu-sub__button'),
            (row) => (row.offsetParent === null ? null : toContent(row)),
        ).filter((top) => top !== null);
        // Nearest row edge at or above the target; the next one below if that would hide the active item.
        const above = rowTops.filter((top) => top <= target);
        const below = rowTops.filter((top) => top > target);
        let snapped = above.length ? Math.max(...above) : 0;
        if (itemBottom !== null && itemBottom > snapped + viewHeight && below.length) {
            snapped = Math.min(...below);
        }
        if (target > 0) {
            sidebarContent.scrollTop = Math.max(0, Math.min(maxScroll, Math.floor(snapped)));
        }
    }

    if (typeof mobileQuery.addEventListener === 'function') {
        mobileQuery.addEventListener('change', onBreakpointChange);
    } else if (typeof mobileQuery.addListener === 'function') {
        mobileQuery.addListener(onBreakpointChange);
    }
    syncTriggerState();

    /* ------------------------------------------------------------ collapsible nav items + icon-mode flyout */

    const flyout = document.createElement('div');
    flyout.className = 'shell-dropdown shell-dropdown--flyout';
    flyout.setAttribute('role', 'menu');
    flyout.hidden = true;
    document.body.appendChild(flyout);

    const buildFlyout = (item) => {
        const label = item.querySelector('[data-sidebar-group-label]')?.textContent.trim() || '';
        const badge = item.querySelector('[data-sidebar-group-badge]')?.textContent.trim() || '';
        flyout.replaceChildren();

        const heading = document.createElement('div');
        heading.className = 'shell-dropdown__label';
        heading.textContent = badge ? `${label} (${badge})` : label;
        const separator = document.createElement('div');
        separator.className = 'shell-dropdown__separator';
        separator.setAttribute('role', 'separator');
        flyout.append(heading, separator);

        item.querySelectorAll('.shell-menu-sub__button').forEach((source) => {
            const link = document.createElement('a');
            link.className = 'shell-dropdown__item';
            link.setAttribute('role', 'menuitem');
            link.href = source.getAttribute('href') || '#';
            if (source.dataset.active === 'true') {
                link.dataset.active = 'true';
                link.setAttribute('aria-current', 'page');
            }
            const icon = source.querySelector('iconify-icon, svg');
            if (icon) {
                const clone = icon.cloneNode(false);
                clone.setAttribute('class', 'shell-dropdown__icon');
                link.appendChild(clone);
            }
            const text = document.createElement('span');
            text.textContent = source.textContent.trim();
            link.appendChild(text);
            flyout.appendChild(link);
        });
    };

    const setCollapsibleState = (item, open, animate = true) => {
        const button = item.querySelector(':scope > [data-sidebar-group-trigger]');
        const panel = item.querySelector(':scope > [data-sidebar-group-panel]');
        if (!button || !panel) {
            return;
        }
        const state = open ? 'open' : 'closed';
        item.dataset.state = state;
        button.dataset.state = state;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (!animate || reduceMotion()) {
            panel.dataset.state = state;
            panel.removeAttribute('data-animate');
            panel.hidden = !open;

            return;
        }

        if (open) {
            panel.hidden = false;
            panel.style.setProperty('--ui-collapsible-height', `${panel.scrollHeight}px`);
            panel.dataset.state = 'open';
        } else {
            panel.style.setProperty('--ui-collapsible-height', `${panel.scrollHeight}px`);
            panel.dataset.state = 'closed';
        }
        panel.setAttribute('data-animate', '');
        panel.addEventListener('animationend', () => {
            panel.removeAttribute('data-animate');
            if (panel.dataset.state === 'closed') {
                panel.hidden = true;
            }
        }, { once: true });
    };

    document.querySelectorAll('[data-sidebar-group-trigger]').forEach((button) => {
        const item = button.closest('[data-sidebar-group]');
        if (!item) {
            return;
        }
        button.addEventListener('click', (event) => {
            if (isCollapsed()) {
                event.preventDefault();
                buildFlyout(item);
                openMenuFor(button, flyout, { side: 'right', align: 'start', offset: 4 }, event.detail === 0);

                return;
            }
            setCollapsibleState(item, item.dataset.state !== 'open');
        });
    });

    /* ------------------------------------------------------------ TopNav overflow ("Diğer") */

    const topNavLinks = document.querySelector('[data-ui-topnav-links]');
    const topNavMore = topNavLinks?.querySelector('[data-ui-topnav-more]');
    const topNavMoreList = topNavMore ? (topNavMore.uiDropdownContent || topNavMore.querySelector('[data-ui-topnav-more-list]')) : null;
    const topNavMoreTrigger = topNavMore?.querySelector('[data-ui-dropdown-trigger]');

    const layoutTopNav = () => {
        if (!topNavLinks || !topNavMore || !topNavMoreList) {
            return;
        }
        const links = [...topNavLinks.querySelectorAll('[data-ui-topnav-link]')];
        links.forEach((link) => { link.dataset.overflow = 'false'; });
        topNavMore.hidden = true;
        if (window.getComputedStyle(topNavLinks).display === 'none') {
            return;
        }
        if (topNavLinks.scrollWidth <= topNavLinks.clientWidth + 1) {
            return;
        }
        topNavMore.hidden = false;
        for (let i = links.length - 1; i > 0 && topNavLinks.scrollWidth > topNavLinks.clientWidth + 1; i -= 1) {
            links[i].dataset.overflow = 'true';
        }
        const hidden = links.filter((link) => link.dataset.overflow === 'true');
        const isActive = (link) => (link.matches('[data-ui-topnav-group]')
            ? link.querySelector('.shell-topnav__group-trigger')?.classList.contains('is-active')
            : link.classList.contains('is-active')) === true;
        const nodes = [];
        let previousWasGroup = false;
        hidden.forEach((link, index) => {
            if (link.matches('[data-ui-topnav-group]')) {
                // A dropdown entry overflows as its own labelled section (label + items).
                const content = link.uiDropdownContent || link.querySelector('[data-ui-dropdown-content]');
                if (!content) {
                    return;
                }
                if (index > 0) {
                    const separator = document.createElement('div');
                    separator.className = 'shell-dropdown__separator';
                    separator.setAttribute('role', 'separator');
                    nodes.push(separator);
                }
                const groups = [...content.querySelectorAll('.shell-dropdown__group')];
                groups.forEach((group) => {
                    const clone = group.cloneNode(true);
                    const label = clone.querySelector('.shell-dropdown__label');
                    const heading = label ? label.textContent.trim() : '';
                    const sectionLabel = groups.length > 1 && heading !== link.dataset.label
                        ? `${link.dataset.label} · ${heading}`
                        : link.dataset.label;
                    if (label) {
                        label.textContent = sectionLabel;
                    }
                    clone.setAttribute('aria-label', sectionLabel);
                    nodes.push(clone);
                });
                previousWasGroup = true;

                return;
            }
            if (previousWasGroup) {
                const separator = document.createElement('div');
                separator.className = 'shell-dropdown__separator';
                separator.setAttribute('role', 'separator');
                nodes.push(separator);
            }
            previousWasGroup = false;
            const item = document.createElement('a');
            item.className = `shell-dropdown__item${isActive(link) ? '' : ' shell-dropdown__item--muted'}`;
            item.setAttribute('role', 'menuitem');
            item.href = link.href;
            item.textContent = link.textContent;
            if (isActive(link)) {
                item.setAttribute('aria-current', 'page');
            }
            nodes.push(item);
        });
        topNavMoreList.replaceChildren(...nodes);
        topNavMoreList.classList.toggle('shell-dropdown--menu', hidden.some((link) => link.matches('[data-ui-topnav-group]')));
        topNavMoreTrigger?.classList.toggle('is-active', hidden.some(isActive));
    };

    if (topNavLinks) {
        layoutTopNav();
        if (document.fonts && document.fonts.ready) {
            document.fonts.ready.then(layoutTopNav).catch(() => {});
        }
        if (typeof ResizeObserver === 'function') {
            let frame = 0;
            const observer = new ResizeObserver(() => {
                window.cancelAnimationFrame(frame);
                frame = window.requestAnimationFrame(layoutTopNav);
            });
            observer.observe(topNavLinks.closest('[data-ui-topnav]') || topNavLinks);
            if (header) {
                observer.observe(header);
            }
        } else {
            window.addEventListener('resize', layoutTopNav);
        }
    }

    /* ------------------------------------------------------------ theme (light | dark | semi-dark | system) */
    /* No stored choice = semi-dark, whatever the OS prefers; "system" follows the OS only when picked in the menu. */
    /* semi-dark = light page with the sidebar on dark tokens (html.semi-dark, see ui/tokens.css). */

    const themeMeta = document.querySelector('meta[name="theme-color"]');
    const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');

    /* No stored choice = semi-dark, whatever the OS says. Same default as admin/partials/theme-boot. */
    const DEFAULT_THEME = 'semi-dark';
    const storedTheme = () => {
        try {
            const value = localStorage.getItem('theme');

            return ['light', 'dark', 'semi-dark', 'system'].includes(value) ? value : DEFAULT_THEME;
        } catch (error) {
            return DEFAULT_THEME;
        }
    };

    const syncThemeItems = (theme) => {
        document.querySelectorAll('[data-ui-theme-value]').forEach((item) => {
            item.setAttribute('aria-checked', item.getAttribute('data-ui-theme-value') === theme ? 'true' : 'false');
        });
    };

    const applyTheme = (theme, persist) => {
        const dark = theme === 'dark' || (theme === 'system' && darkQuery.matches);
        root.classList.add('theme-switching');
        root.classList.toggle('dark', dark);
        root.classList.toggle('light', !dark);
        root.classList.toggle('semi-dark', theme === 'semi-dark');
        root.style.colorScheme = dark ? 'dark' : 'light';
        root.dataset.theme = theme;
        if (themeMeta) {
            themeMeta.setAttribute('content', dark ? '#0a0a0a' : '#ffffff');
        }
        if (persist) {
            try {
                localStorage.setItem('theme', theme);
            } catch (error) {
                // Ignore storage errors.
            }
        }
        syncThemeItems(theme);
        window.requestAnimationFrame(() => window.requestAnimationFrame(() => root.classList.remove('theme-switching')));
        document.dispatchEvent(new CustomEvent('admin:theme-change', { detail: { theme, dark } }));
    };

    document.addEventListener('click', (event) => {
        const item = event.target instanceof Element ? event.target.closest('[data-ui-theme-value]') : null;
        if (!item) {
            return;
        }
        applyTheme(item.getAttribute('data-ui-theme-value') || DEFAULT_THEME, true);
        closeMenu({ restoreFocus: true });
    });

    const onSystemThemeChange = () => {
        if (storedTheme() === 'system') {
            applyTheme('system', false);
        }
    };
    if (typeof darkQuery.addEventListener === 'function') {
        darkQuery.addEventListener('change', onSystemThemeChange);
    } else if (typeof darkQuery.addListener === 'function') {
        darkQuery.addListener(onSystemThemeChange);
    }
    syncThemeItems(storedTheme());
    if (themeMeta) {
        themeMeta.setAttribute('content', root.classList.contains('dark') ? '#0a0a0a' : '#ffffff');
    }

    /* ------------------------------------------------------------ ⌘K command dialog (global search) */

    const command = document.querySelector('[data-ui-command]');
    const commandInput = command?.querySelector('[data-global-search-input]');
    let lastFocusBeforeCommand = null;

    const openCommand = () => {
        if (!command || !command.hidden) {
            return;
        }
        closeMenu();
        hideTooltip();
        lastFocusBeforeCommand = document.activeElement;
        command.hidden = false;
        document.querySelectorAll('[data-global-search-open]').forEach((button) => button.setAttribute('aria-expanded', 'true'));
        commandInput?.focus({ preventScroll: true });
    };

    const closeCommand = () => {
        if (!command || command.hidden) {
            return;
        }
        command.hidden = true;
        document.querySelectorAll('[data-global-search-open]').forEach((button) => button.setAttribute('aria-expanded', 'false'));
        if (lastFocusBeforeCommand instanceof HTMLElement) {
            lastFocusBeforeCommand.focus({ preventScroll: true });
        }
    };

    document.querySelectorAll('[data-global-search-open]').forEach((button) => {
        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', openCommand);
    });
    command?.querySelectorAll('[data-ui-command-close]').forEach((node) => node.addEventListener('click', closeCommand));

    // Capture phase: runs before global-search.js (which focuses its input on the same shortcut).
    window.addEventListener('keydown', (event) => {
        if (!command) {
            return;
        }
        const isShortcut = (event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === 'k';
        if (isShortcut && command.hidden && isInRichEditor(event.target)) {
            return;
        }
        if (isShortcut) {
            if (command.hidden) {
                openCommand();
            } else {
                event.preventDefault();
                event.stopImmediatePropagation();
                closeCommand();
            }

            return;
        }
        if (command.hidden) {
            return;
        }
        if (event.key === 'Escape') {
            closeCommand();
        } else if (event.key === 'Tab') {
            const content = command.querySelector('.shell-command__content');
            const focusables = content ? [...content.querySelectorAll(FOCUSABLE)].filter((node) => node.offsetParent !== null) : [];
            if (focusables.length > 0) {
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        }
    }, true);

    if (!isMac()) {
        document.querySelectorAll('[data-ui-shortcut-kbd]').forEach((kbd) => {
            kbd.innerHTML = '<span class="shell-search__cmd">Ctrl</span>K';
        });
    }

    /* ------------------------------------------------------------ header shadow when the page scrolls */

    if (header && main) {
        const syncScrolled = () => {
            header.dataset.scrolled = main.scrollTop > 10 ? 'true' : 'false';
        };
        main.addEventListener('scroll', syncScrolled, { passive: true });
        syncScrolled();
    }

    /* ------------------------------------------------------------ limit bars fill once, when the screen opens */

    // Parts replaced later (package screen, mail lists) show their bars filled; see "Motion" in components.css.
    window.setTimeout(() => { document.documentElement.dataset.uiSettled = ''; }, 1000);

    window.DeamonAdminShell = {
        toggleSidebar,
        setCollapsed,
        openCommand,
        closeCommand,
        applyTheme: (theme) => applyTheme(theme, true),
        closeMenu,
    };
})();
