/*
 * Mail panel: the customer's mail manager (posta.codron.co) and the same panel inside Plane.
 *
 *   MailPanel.mount(element, options)  ->  { go(page), refresh(), destroy() }
 *
 * options
 *   base       API root; the paths below it are routes/comail-endpoints.php
 *   csrf       token sent as X-CSRF-TOKEN with every write
 *   page       first page: kutular | yonlendirmeler | guvenlik | alan-adlari | tasima | paket
 *   features   flags, all true unless given: manage (every write), remove (every delete),
 *              passwordLink, webmail, domains, migration, billing
 *   favorites  addresses starred by the manager
 *   urls       { favorites, login, logout, pages: { kutular: '/kutular', ... } }; all optional.
 *              Without `favorites` there is no star, without `pages` the address bar stays as it is.
 *   header     { title, account: { name, email }, links: [{ label, url }] }; without it the panel
 *              draws only its tabs (embedded in a page that already has a header)
 *
 * An element with data-mail-panel='<options as JSON>' is mounted by itself.
 *
 * Everything from the API goes into the page as text (h() has no HTML path). Passwords and reset
 * links live only in the open sheet: closing it drops the nodes, nothing is stored.
 */
(function () {
    'use strict';

    // One row per API endpoint; MailPanelPageTest compares this list with the route file.
    const ENDPOINTS = {
        overview: ['GET', '/overview'],
        security: ['GET', '/security'],
        dmarcSave: ['POST', '/domains/{domain}/dmarc'],
        spam: ['GET', '/mailboxes/{address}/spam'],
        spamSave: ['PUT', '/mailboxes/{address}/spam'],
        spamAdd: ['POST', '/mailboxes/{address}/spam/{list}'],
        spamRemove: ['DELETE', '/mailboxes/{address}/spam/{list}/{id}'],
        quarantine: ['GET', '/quarantine'],
        quarantineRelease: ['POST', '/quarantine/{id}/release'],
        quarantineDelete: ['DELETE', '/quarantine/{id}'],
        domainAdd: ['POST', '/domains'],
        domainRemove: ['DELETE', '/domains/{domain}'],
        dns: ['GET', '/domains/{domain}/dns'],
        dnsApply: ['POST', '/domains/{domain}/dns'],
        domainActivate: ['POST', '/domains/{domain}/activate'],
        mailboxes: ['GET', '/mailboxes'],
        mailboxCreate: ['POST', '/mailboxes'],
        mailboxBulk: ['POST', '/mailboxes/bulk'],
        mailboxUpdate: ['PATCH', '/mailboxes/{address}'],
        mailboxDelete: ['DELETE', '/mailboxes/{address}'],
        passwordLink: ['POST', '/mailboxes/{address}/password-link'],
        autoreply: ['GET', '/mailboxes/{address}/autoreply'],
        autoreplySave: ['PUT', '/mailboxes/{address}/autoreply'],
        webmailLogin: ['POST', '/mailboxes/{address}/webmail-login'],
        aliases: ['GET', '/aliases'],
        aliasCreate: ['POST', '/aliases'],
        aliasUpdate: ['PATCH', '/aliases/{id}'],
        aliasDelete: ['DELETE', '/aliases/{id}'],
        collector: ['GET', '/collector'],
        catchAllSave: ['PUT', '/collector/catch-all'],
        copyCreate: ['POST', '/collector/copies'],
        copyUpdate: ['PATCH', '/collector/copies/{id}'],
        copyDelete: ['DELETE', '/collector/copies/{id}'],
        hposta: ['GET', '/migrations/hposta'],
        hpostaStart: ['POST', '/migrations/hposta'],
        migrations: ['GET', '/migrations'],
        migrationCreate: ['POST', '/migrations'],
        migrationDelete: ['DELETE', '/migrations/{id}'],
        billing: ['GET', '/billing'],
        orderCreate: ['POST', '/billing/orders'],
        orderTransferred: ['POST', '/billing/orders/{id}/transfer-reported'],
        orderCancel: ['POST', '/billing/orders/{id}/cancel'],
    };

    const PAGES = {
        kutular: { title: 'Posta kutuları', tab: 'Kutular' },
        yonlendirmeler: { title: 'Yönlendirmeler', tab: 'Yönlendirmeler' },
        guvenlik: { title: 'Güvenlik', tab: 'Güvenlik' },
        'alan-adlari': { title: 'Alan adları', feature: 'domains' },
        tasima: { title: 'Taşıma', feature: 'migration' },
        paket: { title: 'Paket', feature: 'billing' },
    };

    const PASSWORD_MIN = 6;
    const PASSWORD_MAX = 128;
    const BULK_MAX = 100;
    const TOOLS_FROM = 4;
    const ALMOST_FULL = 80;
    const MB = 1048576;
    const LOCAL_PART = /^(?=[a-z0-9])(?=.*[a-z0-9]$)[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/;
    const EMAIL = /^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/;

    const PRESETS = [
        ['h-posta', 'Hostinger (H-Posta)', 'imap.hostinger.com', 993, 'SSL', 'Eski kutunuzun adresini ve şifresini girin.'],
        ['gmail', 'Gmail', 'imap.gmail.com', 993, 'SSL', 'Gmail normal şifreyi kabul etmez. Google hesabında 2 adımlı doğrulamayı açıp bir uygulama şifresi oluşturun ve onu girin.'],
        ['outlook', 'Outlook / Microsoft 365', 'outlook.office365.com', 993, 'SSL', 'Hesapta IMAP erişimi açık olmalı. 2 adımlı doğrulama varsa uygulama şifresi gerekir.'],
        ['yandex', 'Yandex', 'imap.yandex.com', 993, 'SSL', 'Yandex ayarlarında IMAP erişimini açın; uygulama şifresi önerilir.'],
        ['zoho', 'Zoho', 'imap.zoho.eu', 993, 'SSL', 'Zoho ayarlarında IMAP erişimini açın.'],
        ['custom', 'Diğer', '', 993, 'SSL', 'Eski sağlayıcınızın IMAP sunucusunu, portunu ve güvenlik türünü girin.'],
    ];

    // ── DOM ─────────────────────────────────────────────────────────────

    const ICONS = {
        chevron: 'M6 3l5 5-5 5',
        back: 'M10 3L5 8l5 5',
        close: 'M3.5 3.5l9 9M12.5 3.5l-9 9',
        plus: 'M8 3v10M3 8h10',
        search: 'M7 2.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9zM10.3 10.3L14 14',
        filter: 'M2 3.5h12L9.5 8.7v3.8l-3 1.3V8.7z',
        star: 'M8 1.9l1.9 3.9 4.2.6-3 3 .7 4.2L8 11.6l-3.8 2 .7-4.2-3-3 4.2-.6z',
        select: 'M2 4l1.3 1.3L5.5 3M2 11l1.3 1.3L5.5 10M8.5 4.5H14M8.5 11.5H14',
        eye: 'M1.5 8S4 3.5 8 3.5 14.5 8 14.5 8 12 12.5 8 12.5 1.5 8 1.5 8zM8 6a2 2 0 1 0 0 4 2 2 0 0 0 0-4z',
        eyeOff: 'M2 2l12 12M6.3 3.7A7 7 0 0 1 8 3.5c4 0 6.5 4.5 6.5 4.5a12 12 0 0 1-1.9 2.4M4 5a12 12 0 0 0-2.5 3S4 12.5 8 12.5c1 0 1.9-.3 2.7-.7',
        refresh: 'M13.5 8a5.5 5.5 0 1 1-1.7-4M13.5 2v3h-3',
        copy: 'M5.5 5.5h8v8h-8zM10.5 5.5v-3h-8v8h3',
        more: 'M3.5 8h.01M8 8h.01M12.5 8h.01',
        external: 'M6.5 3.5h-3v9h9v-3M9 2.5h4.5V7M13.5 2.5L7.5 8.5',
        minus: 'M3.5 8h9',
    };

    function append(node, child) {
        if (child === null || child === undefined || child === false) return;
        if (Array.isArray(child)) {
            child.forEach((item) => append(node, item));
            return;
        }
        node.appendChild(child instanceof Node ? child : document.createTextNode(String(child)));
    }

    /** Element from tag, attributes and children. Strings become text nodes, never HTML. */
    function h(tag, attrs, ...children) {
        const node = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([key, value]) => {
            if (value === null || value === undefined || value === false) return;
            if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else if (key === 'value') node.value = value;
            else if (key === 'checked') node.checked = true;
            else if (value === true) node.setAttribute(key, '');
            else node.setAttribute(key, String(value));
        });
        append(node, children);
        return node;
    }

    function icon(name, size) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        const px = String(size || 16);
        [['viewBox', '0 0 16 16'], ['width', px], ['height', px], ['aria-hidden', 'true'], ['class', 'mp-icon mp-icon--' + name]]
            .forEach(([key, value]) => svg.setAttribute(key, value));
        const path = document.createElementNS(ns, 'path');
        path.setAttribute('d', ICONS[name]);
        svg.appendChild(path);
        return svg;
    }

    let counter = 0;
    const uid = (prefix) => 'mp-' + prefix + '-' + (++counter);

    /** Only http(s) addresses may become links; anything else from the API is dropped. */
    function safeUrl(value) {
        try {
            const url = new URL(String(value), window.location.href);
            return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
        } catch (error) {
            return null;
        }
    }

    // ── Text ────────────────────────────────────────────────────────────

    const number = (value, digits) => new Intl.NumberFormat('tr-TR', { maximumFractionDigits: digits || 0 }).format(value);
    const sizeMb = (mb) => (mb >= 1024 ? number(mb / 1024, 1) + ' GB' : number(mb) + ' MB');
    const sizeBytes = (bytes) => {
        const mb = bytes / MB;
        return mb >= 100 ? number(Math.max(mb / 1024, 0.1), 1) + ' GB' : number(Math.max(1, Math.round(mb))) + ' MB';
    };
    const money = (amount, currency) => new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(amount)
        + ' ' + (String(currency || 'TRY').toUpperCase() === 'TRY' ? 'TL' : String(currency).toUpperCase());

    function dateText(value, withTime) {
        const date = value ? new Date(value) : null;
        if (!date || Number.isNaN(date.getTime())) return '';
        const format = { timeZone: 'Europe/Istanbul', day: 'numeric', month: 'long', year: 'numeric' };
        if (withTime) Object.assign(format, { hour: '2-digit', minute: '2-digit' });
        return new Intl.DateTimeFormat('tr-TR', format).format(date);
    }

    /** Search key without case and Turkish marks: "Işık" is found by "isik". */
    const fold = (value) => String(value).toLocaleLowerCase('tr').replace(/ı/g, 'i').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const domainOf = (address) => address.slice(address.lastIndexOf('@') + 1);

    function usageText(box) {
        if (!box.quota_mb) return box.used_bytes ? sizeBytes(box.used_bytes) + ' dolu, sınır yok' : 'Sınır yok';
        if (box.used_bytes <= 0) return sizeMb(box.quota_mb) + ' alan boş';
        if (box.percent >= 100) return sizeMb(box.quota_mb) + ' alanın tamamı dolu';
        if (box.percent >= 90) return sizeMb(box.quota_mb) + ' alan, %' + box.percent + ' dolu';
        return sizeMb(box.quota_mb) + ' alanın ' + sizeBytes(box.used_bytes) + '’ı dolu';
    }

    const secureText = (value) => ({ SSL: 'SSL/TLS', TLS: 'STARTTLS', STARTTLS: 'STARTTLS' }[String(value).toUpperCase()] || 'Yok');
    const periodText = (value) => ({ monthly: 'Aylık', yearly: 'Yıllık' }[value] || '');
    const methodText = (value) => ({ iyzico: 'Kart', paytr: 'Kart', eft: 'Havale / EFT' }[value] || '');
    const orderText = (value) => ({
        paid: 'Ödendi',
        awaiting_transfer: 'Havale bekleniyor',
        transfer_reported: 'Havale bildirildi',
        failed: 'Başarısız',
        canceled: 'İptal edildi',
        expired: 'Süresi doldu',
    }[value] || 'Ödeme bekleniyor');

    // ── Passwords ───────────────────────────────────────────────────────

    function randomIndex(max) {
        const limit = Math.floor(256 / max) * max;
        const buffer = new Uint8Array(1);
        do window.crypto.getRandomValues(buffer); while (buffer[0] >= limit);
        return buffer[0] % max;
    }

    /** 16 readable characters (no 0/O, 1/l/I) with an upper, a lower, a digit and a symbol. */
    function generatePassword() {
        const sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#%+-=?@_'];
        const all = sets.join('');
        const chars = sets.map((set) => set[randomIndex(set.length)]);
        while (chars.length < 16) chars.push(all[randomIndex(all.length)]);
        for (let i = chars.length - 1; i > 0; i -= 1) {
            const j = randomIndex(i + 1);
            [chars[i], chars[j]] = [chars[j], chars[i]];
        }
        return chars.join('');
    }

    const COMMON = new Set(['123456', '1234567', '12345678', '123456789', '1234567890', '111111', '000000', '123123', '654321',
        'abc123', 'abcdef', 'qwerty', 'qwerty123', 'password', 'password1', 'iloveyou', 'welcome', 'admin', 'admin123', 'sifre', 'sifre123',
        'parola', 'parola123', 'deneme', 'deneme123', 'galatasaray', 'fenerbahce', 'besiktas', 'trabzonspor', 'turkiye']);
    const SEQUENCES = ['abcdefghijklmnopqrstuvwxyz', '01234567890', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm'];

    /** Advice only; the server checks nothing but the length. Same scale as the CMS. */
    function strength(value) {
        const chars = Array.from(value);
        const lower = value.toLowerCase();
        const classes = [/[a-zçğıöşü]/, /[A-ZÇĞİÖŞÜ]/, /[0-9]/, /[^A-Za-z0-9çğıöşüÇĞİÖŞÜ]/].filter((pattern) => pattern.test(value)).length;
        const common = COMMON.has(lower.replace(/[^a-z0-9]/g, ''));
        let weak = /(.)\1{2,}/.test(value) || new Set(chars).size <= Math.max(2, Math.floor(chars.length / 3));
        for (let i = 0; !weak && i + 4 <= lower.length; i += 1) {
            const part = lower.slice(i, i + 4);
            const reversed = Array.from(part).reverse().join('');
            weak = SEQUENCES.some((row) => row.includes(part) || row.includes(reversed));
        }
        const points = [chars.length >= 8, chars.length >= 12, chars.length >= 16, classes >= 2, classes >= 3].filter(Boolean).length - (weak ? 1 : 0);
        const level = common || chars.length < 8 ? 1 : (points >= 4 ? 3 : (points >= 2 ? 2 : 1));
        const tip = common ? 'Çok yaygın bir şifre; tahmin edilmesi kolay.'
            : level === 3 ? 'İyi bir şifre.'
                : weak ? 'Tekrar eden ya da sıralı karakterler şifreyi zayıflatır.'
                    : 'Daha uzun yazın ya da harf, rakam ve sembol karıştırın.';
        return { level, label: ['', 'Zayıf', 'Orta', 'Güçlü'][level], tip };
    }

    class PanelError extends Error {
        constructor(kind, message, code) {
            super(message);
            this.kind = kind;
            this.code = code || kind;
        }
    }

    // ── Panel ───────────────────────────────────────────────────────────

    function mount(root, options) {
        const opts = Object.assign({ base: '', csrf: '', page: 'kutular', favorites: [] }, options);
        const urls = Object.assign({ pages: {} }, opts.urls);
        const has = Object.assign({
            manage: true, remove: true, passwordLink: true, webmail: true, domains: true, migration: true, billing: true,
        }, opts.features);
        const canRemove = has.manage && has.remove;
        const favorites = new Set(opts.favorites || []);
        const cache = new Map();
        const listeners = new AbortController();
        const listen = (target, type, handler) => target.addEventListener(type, handler, { signal: listeners.signal });
        const pageAllowed = (page) => !!PAGES[page] && (!PAGES[page].feature || has[PAGES[page].feature]);

        let page = pageAllowed(opts.page) ? opts.page : 'kutular';
        let drawToken = 0;
        let dialog = null;
        const boxes = { q: '', sort: 'address', dir: 'asc', domain: '', status: '', full: false, favorites: false, pending: false };
        const forwards = { q: '', kind: '', status: '', domain: '' };
        const moves = { q: '', status: '', active: '' };
        let selected = null; // Set of addresses while selecting
        let billingPeriod = null;
        let quarantineShown = 20;
        let returnedOrder = null;
        let moved = false; // the reader changed page: the new title takes the focus

        // ── API ─────────────────────────────────────────────────────────

        async function request(method, url, body) {
            const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            if (method !== 'GET') headers['X-CSRF-TOKEN'] = opts.csrf;
            if (body !== undefined) headers['Content-Type'] = 'application/json';
            const abort = new AbortController();
            const timer = window.setTimeout(() => abort.abort(), 90000);
            let response;
            let json = null;
            try {
                response = await fetch(url, {
                    method, headers, credentials: 'same-origin', cache: 'no-store', signal: abort.signal,
                    body: body === undefined ? undefined : JSON.stringify(body),
                });
                json = await response.json().catch(() => null);
            } catch (error) {
                if (navigator.onLine === false) throw new PanelError('offline', 'İnternet bağlantınız yok. Bağlantı gelince yeniden deneyin.');
                throw new PanelError('unreachable', method === 'GET'
                    ? 'Sunucudan yanıt alınamadı. Biraz sonra yeniden deneyin.'
                    : 'Sunucudan yanıt alınamadı. İşlem yapılmış olabilir; listeyi yenileyip kontrol edin.');
            } finally {
                window.clearTimeout(timer);
            }
            if (response.ok && (response.status === 204 || (json && json.ok !== false))) {
                // The page around the panel shows counts of its own.
                if (method !== 'GET') root.dispatchEvent(new CustomEvent('mail-panel:changed', { bubbles: true }));
                return json || {};
            }

            const own = json && json.ok === false && typeof json.message === 'string' ? json.message : null;
            const code = json && typeof json.error === 'string' ? json.error : '';
            if (response.status === 401) throw new PanelError('auth', 'Oturumunuz kapandı. Devam etmek için yeniden giriş yapın.');
            if (response.status === 419) throw new PanelError('expired', 'Sayfa uzun süre açık kaldı. Sayfayı yenileyip yeniden deneyin.');
            if (response.status === 429) {
                const wait = parseInt(response.headers.get('Retry-After') || '', 10);
                throw new PanelError('rate', 'Kısa sürede çok fazla işlem yapıldı. ' + (wait > 0 ? wait + ' saniye' : 'Bir dakika') + ' sonra yeniden deneyin.');
            }
            if (code === 'comail_not_configured') throw new PanelError('setup', own || 'E-posta hizmeti henüz hazır değil.', code);
            if (code === 'provider_unreachable' || response.status >= 502) {
                throw new PanelError('unreachable', own || 'Posta sunucusuna şu an ulaşılamıyor. Biraz sonra yeniden deneyin.', code);
            }
            if (response.status === 403 && !own) throw new PanelError('api', 'Bu işlem için yetkiniz yok.');
            throw new PanelError('api', own || 'İşlem yapılamadı. Biraz sonra yeniden deneyin.', code);
        }

        function call(name, params, body) {
            const [method, path] = ENDPOINTS[name];
            const url = String(opts.base).replace(/\/+$/, '') + path.replace(/\{(\w+)\}/g, (match, key) => encodeURIComponent(params[key]));
            return request(method, url, body);
        }

        /** Reads are kept until a write forgets them: the API allows 60 requests a minute. */
        function read(name) {
            if (!cache.has(name)) {
                const promise = call(name, {});
                cache.set(name, promise);
                promise.catch(() => { if (cache.get(name) === promise) cache.delete(name); });
            }
            return cache.get(name);
        }
        const forget = (...names) => names.forEach((name) => cache.delete(name));

        // ── Building blocks ─────────────────────────────────────────────

        const live = h('div', { class: 'mp-toast', role: 'status', 'aria-live': 'polite' });
        let toastTimer = 0;
        function toast(text) {
            window.clearTimeout(toastTimer);
            const target = dialog ? dialog.live : live;
            target.textContent = text;
            target.classList.add('is-on');
            toastTimer = window.setTimeout(() => {
                target.classList.remove('is-on');
                target.textContent = '';
            }, 3200);
        }

        async function copyText(text) {
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const area = h('textarea', { class: 'mp-offscreen', readonly: true, 'aria-hidden': 'true', value: text });
                    (dialog ? dialog.element : root).appendChild(area);
                    area.select();
                    const done = document.execCommand('copy');
                    area.remove();
                    if (!done) throw new Error('copy');
                }
                toast('Kopyalandı');
            } catch (error) {
                toast('Kopyalanamadı; metni seçip kopyalayın.');
            }
        }

        const iconButton = (name, label, onclick, extra) => h('button', Object.assign({
            type: 'button', class: 'mp-iconbtn', 'aria-label': label, title: label, onclick,
        }, extra), icon(name));
        const copyButton = (value, label) => iconButton('copy', label + ' kopyala', () => copyText(value));
        const button = (label, onclick, kind, extra) => h('button', Object.assign({
            type: 'button', class: 'mp-btn' + (kind ? ' mp-btn--' + kind : ''), onclick,
        }, extra), label);
        const link = (label, onclick, extra) => h('button', Object.assign({ type: 'button', class: 'mp-link', onclick }, extra), label);
        const outLink = (label, url, className) => {
            const href = safeUrl(url);
            return href ? h('a', { class: className || 'mp-link', href, target: '_blank', rel: 'noopener noreferrer' }, label) : null;
        };

        const note = (text) => h('p', { class: 'mp-note' }, text);
        const caption = (text) => h('h3', { class: 'mp-caption' }, text);
        const group = (...rows) => h('div', { class: 'mp-group' }, rows);

        /** A long value (an address, a record) goes under its title on a phone. */
        const longRow = (value) => (typeof value === 'string' && value.length > 20 ? ' mp-row--long' : '');

        /** Row that opens something. */
        function navRow(label, onclick, extra) {
            const o = extra || {};
            return h('button', { type: 'button', class: 'mp-row' + longRow(o.value) + (o.tone ? ' mp-row--' + o.tone : ''), onclick, 'data-key': o.key, 'aria-haspopup': 'dialog' },
                h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, label), o.hint ? h('span', { class: 'mp-row-hint' }, o.hint) : null),
                o.value ? h('span', { class: 'mp-row-value' }, o.value) : null,
                icon(o.icon || 'chevron', 14));
        }

        /** Row that only tells. */
        function factRow(label, value, extra) {
            const o = extra || {};
            return h('div', { class: 'mp-row mp-row--fact' + longRow(value) },
                h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, label), o.hint ? h('span', { class: 'mp-row-hint' }, o.hint) : null),
                h('span', { class: 'mp-row-value' + (o.tone ? ' is-' + o.tone : '') }, value), o.after || null);
        }

        const meter = (percent, label) => {
            const value = Math.max(0, Math.min(100, Math.round(percent)));
            const fill = h('span', { class: 'mp-meter-fill' + (value >= 90 ? ' is-full' : '') });
            fill.style.width = value + '%';
            return h('span', { class: 'mp-meter', role: 'meter', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': value, 'aria-label': label }, fill);
        };

        const skeleton = (rows) => h('div', { class: 'mp-group mp-skeleton', 'aria-busy': 'true' },
            h('span', { class: 'mp-sr' }, 'Yükleniyor'),
            Array.from({ length: rows || 3 }, () => h('div', { class: 'mp-row mp-row--fact', 'aria-hidden': 'true' }, h('span', { class: 'mp-bone' }), h('span', { class: 'mp-bone mp-bone--short' }))));

        const empty = (title, text, action) => h('div', { class: 'mp-group mp-empty' }, h('p', { class: 'mp-empty-title' }, title), text ? h('p', { class: 'mp-empty-text' }, text) : null, action || null);

        function errorAction(error, retry) {
            if (error.kind === 'auth' && urls.login) return h('a', { class: 'mp-btn', href: safeUrl(urls.login) }, 'Giriş yap');
            if (error.kind === 'auth' || error.kind === 'expired') return button('Sayfayı yenile', () => window.location.reload());
            return retry && error.kind !== 'setup' ? button('Yeniden dene', retry) : null;
        }

        /** Whole page or sheet could not be read. */
        function errorState(error, retry) {
            const titles = {
                offline: 'Bağlantı yok', unreachable: 'Posta sunucusuna ulaşılamıyor', auth: 'Oturum kapandı', expired: 'Sayfa eskidi',
                rate: 'Biraz bekleyin', setup: 'E-posta hizmeti hazırlanıyor',
            };
            return h('div', { class: 'mp-group mp-empty', role: 'alert', 'data-error': error.kind || 'api' },
                h('p', { class: 'mp-empty-title' }, titles[error.kind] || 'Bilgiler alınamadı'),
                h('p', { class: 'mp-empty-text' }, error.message || 'Biraz sonra yeniden deneyin.'),
                errorAction(error, retry));
        }

        function field(label, control, hint) {
            const id = control.id || uid('f');
            control.id = id;
            const hintId = hint ? id + '-hint' : null;
            if (hintId) control.setAttribute('aria-describedby', hintId);
            return h('div', { class: 'mp-field' }, h('label', { for: id }, label), control.closest('.mp-control') || control,
                hint ? h('p', { class: 'mp-hint', id: hintId }, hint) : null);
        }
        const input = (attrs) => h('input', Object.assign({ class: 'mp-input', type: 'text' }, attrs));
        const plainInput = (attrs) => input(Object.assign({ autocomplete: 'off', autocapitalize: 'none', autocorrect: 'off', spellcheck: 'false' }, attrs));
        const select = (choices, value, attrs) => {
            const node = h('select', Object.assign({ class: 'mp-input mp-select' }, attrs), choices.map(([key, label]) => h('option', { value: key }, label)));
            if (value !== undefined && value !== null) node.value = value;
            return node;
        };

        function switchRow(label, checked, hint, attrs) {
            const id = uid('s');
            const control = h('input', Object.assign({ type: 'checkbox', role: 'switch', class: 'mp-switch', id, checked: !!checked, 'aria-describedby': hint ? id + '-hint' : null }, attrs));
            return {
                control,
                node: h('div', { class: 'mp-row mp-row--fact' },
                    h('label', { class: 'mp-row-main', for: id }, h('span', { class: 'mp-row-title' }, label), hint ? h('span', { class: 'mp-row-hint', id: id + '-hint' }, hint) : null), control),
            };
        }

        /** One of a few choices, all in view. */
        function choices(legend, items, value, onchange) {
            const name = uid('c');
            const node = h('fieldset', { class: 'mp-choices' }, h('legend', { class: 'mp-sr' }, legend), items.map(([key, label, hint]) => {
                const id = uid('r');
                return h('label', { class: 'mp-row mp-row--choice', for: id },
                    h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, label), hint ? h('span', { class: 'mp-row-hint' }, hint) : null),
                    h('input', { type: 'radio', class: 'mp-radio', id, name, value: key, checked: key === value, onchange: () => onchange && onchange(key) }));
            }));
            return { node: h('div', { class: 'mp-group' }, node), get value() { const on = node.querySelector('input:checked'); return on ? on.value : null; } };
        }

        const consent = (content) => {
            const box = h('input', { type: 'checkbox', class: 'mp-check', id: uid('k') });
            return { box, node: h('label', { class: 'mp-consent', for: box.id }, box, h('span', {}, content)) };
        };

        /**
         * Form with one main button. `submit` returns a promise; what it throws is shown above the button.
         */
        function form(children, label, submit, extra) {
            const o = extra || {};
            const alert = h('div', { class: 'mp-alert', role: 'alert', hidden: true });
            const main = h('button', { type: 'submit', class: 'mp-btn mp-btn--main' + (o.danger ? ' mp-btn--danger' : ''), disabled: o.disabled }, label);
            const node = h('form', { class: 'mp-form', novalidate: true, autocomplete: 'off' }, children, alert, main);
            let busy = false;
            node.addEventListener('input', () => { if (dialog) dialog.dirty = true; });
            node.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (busy || main.disabled) return;
                busy = true;
                alert.hidden = true;
                node.setAttribute('aria-busy', 'true');
                main.setAttribute('aria-disabled', 'true');
                main.textContent = o.busy || 'Kaydediliyor…';
                try {
                    await submit();
                } catch (error) {
                    showError(alert, error);
                    if (error.field) error.field.focus();
                } finally {
                    busy = false;
                    node.removeAttribute('aria-busy');
                    main.removeAttribute('aria-disabled');
                    main.textContent = label;
                }
            });
            return { node, main };
        }

        function showError(target, error) {
            if (!(error instanceof PanelError)) window.console.error(error);
            const known = error instanceof PanelError;
            target.replaceChildren(h('p', {}, known ? error.message : 'Beklenmeyen bir sorun oldu. Sayfayı yenileyip yeniden deneyin.'));
            if (known) append(target, ['auth', 'expired'].includes(error.kind) ? errorAction(error) : null);
            target.hidden = false;
            target.scrollIntoView({ block: 'nearest' });
        }

        function invalid(message, control) {
            const error = new PanelError('api', message, 'invalid');
            error.field = control;
            return error;
        }

        /** Runs one action from a plain button or row; errors go to `alert`. */
        async function act(control, alert, work) {
            if (control.getAttribute('aria-busy') === 'true') return;
            control.setAttribute('aria-busy', 'true');
            alert.hidden = true;
            try {
                await work();
            } catch (error) {
                showError(alert, error);
            } finally {
                control.removeAttribute('aria-busy');
            }
        }
        const alertBox = () => h('div', { class: 'mp-alert', role: 'alert', hidden: true });

        /** Reads something for a sheet: skeleton, then content, or an error with a retry. */
        function loaded(load, draw, rows) {
            const slot = h('div', { class: 'mp-slot' });
            const run = async () => {
                slot.replaceChildren(skeleton(rows));
                try {
                    const data = await load();
                    slot.replaceChildren();
                    append(slot, draw(data, run));
                } catch (error) {
                    if (!(error instanceof PanelError)) window.console.error(error);
                    slot.replaceChildren(errorState(error, run));
                }
            };
            run();
            return slot;
        }

        /** Password input with show/hide, generate and a strength hint. */
        function passwordField(label, hint) {
            const control = plainInput({ type: 'password', maxlength: PASSWORD_MAX, autocomplete: 'new-password' });
            const eye = iconButton('eye', 'Şifreyi göster', () => show(control.type === 'password'));
            const show = (on) => {
                control.type = on ? 'text' : 'password';
                const text = on ? 'Şifreyi gizle' : 'Şifreyi göster';
                eye.replaceChildren(icon(on ? 'eyeOff' : 'eye'));
                eye.setAttribute('aria-label', text);
                eye.title = text;
            };
            const bar = h('span', { class: 'mp-strength-bar' });
            const text = h('span', { class: 'mp-strength-text' });
            const strengthNode = h('p', { class: 'mp-strength', hidden: true, 'aria-live': 'polite' }, bar, text);
            const update = () => {
                strengthNode.hidden = control.value === '';
                if (control.value === '') return;
                const result = strength(control.value);
                strengthNode.dataset.level = result.level;
                text.textContent = result.label + '. ' + result.tip;
            };
            control.addEventListener('input', update);
            const generate = iconButton('refresh', 'Güvenli şifre üret', () => {
                control.value = generatePassword();
                show(true);
                update();
                control.dispatchEvent(new Event('input', { bubbles: true }));
            });
            h('div', { class: 'mp-control' }, control, eye, generate);
            return {
                control,
                node: h('div', {}, field(label, control, hint || 'En az ' + PASSWORD_MIN + ' karakter.'), strengthNode),
                read() {
                    const length = Array.from(control.value).length;
                    if (length < PASSWORD_MIN || length > PASSWORD_MAX) throw invalid('Şifre en az ' + PASSWORD_MIN + ', en fazla ' + PASSWORD_MAX + ' karakter olmalı.', control);
                    return control.value;
                },
            };
        }

        function quotaSteps(max, current) {
            const steps = [256, 512, 1024, 1536];
            for (let mb = 2048; mb <= max; mb += mb < 20480 ? 1024 : (mb < 102400 ? 5120 : 10240)) steps.push(mb);
            return Array.from(new Set(steps.filter((mb) => mb <= max).concat([max], current ? [current] : []))).filter((mb) => mb >= 1).sort((a, b) => a - b);
        }

        /** Slider over sensible sizes; the current and the largest allowed size are always on it. */
        function quotaField(label, value, max, onchange) {
            const steps = quotaSteps(Math.max(max, value || 1), value);
            let index = Math.max(0, steps.indexOf(value));
            if (!steps.includes(value)) index = steps.length - 1;
            const shown = h('strong', {}, sizeMb(steps[index]));
            const id = uid('q');
            const range = h('input', { type: 'range', id, class: 'mp-range', min: '0', max: String(steps.length - 1), step: '1', 'aria-valuetext': sizeMb(steps[index]) });
            range.value = String(index);
            range.addEventListener('input', () => {
                index = Number(range.value);
                shown.textContent = sizeMb(steps[index]);
                range.setAttribute('aria-valuetext', sizeMb(steps[index]));
                if (onchange) onchange(steps[index]);
            });
            return {
                node: h('div', { class: 'mp-group mp-quota' }, h('div', { class: 'mp-quota-head' }, h('label', { for: id }, label), shown), steps.length > 1 ? range : null),
                get value() { return steps[index]; },
            };
        }

        // ── Sheet ───────────────────────────────────────────────────────

        /**
         * One native dialog with a stack of views. A view is a function (sheet) => { title, subtitle, content }.
         * Going back draws the view below again, so what was typed or shown in a closed view is gone.
         */
        function openSheet(view) {
            if (dialog) dialog.close();
            const opener = document.activeElement;
            const openerKey = opener && opener.getAttribute ? opener.getAttribute('data-key') : null;
            const titleId = uid('t');
            const element = h('dialog', { class: 'mp-sheet', 'aria-labelledby': titleId });
            const body = h('div', { class: 'mp-sheet-in' });
            const sheet = { element, live: h('div', { class: 'mp-toast', role: 'status', 'aria-live': 'polite' }), dirty: false, push, replace, finish, back, close, redraw: draw };
            const stack = [view];
            const page = document.documentElement;
            const before = [page.style.overflow, page.style.paddingRight];
            const gap = window.innerWidth - page.clientWidth;

            function draw() {
                sheet.dirty = false;
                const current = stack[stack.length - 1](sheet);
                const heading = h('h2', { id: titleId, tabindex: '-1' }, current.title);
                body.replaceChildren(
                    h('div', { class: 'mp-sheet-head' },
                        stack.length > 1 ? iconButton('back', 'Geri', back, { class: 'mp-iconbtn mp-round' }) : null,
                        h('div', { class: 'mp-sheet-title' }, heading, current.subtitle ? h('p', {}, current.subtitle) : null),
                        iconButton('close', 'Kapat', close, { class: 'mp-iconbtn mp-round' })),
                    h('div', { class: 'mp-sheet-body' }, current.content));
                heading.focus();
            }
            function push(next) { stack.push(next); draw(); }
            function replace(next) { stack[stack.length - 1] = next; draw(); }
            /** The result of a finished task: nothing to go back to. */
            function finish(next) { stack.splice(0, stack.length, next); draw(); }
            function back() { if (stack.length > 1) { stack.pop(); draw(); } else close(); }
            function close() { if (element.open) element.close(); gone(); }

            element.append(body, sheet.live);
            // Esc closes the dialog by itself; the event then does the same cleaning.
            element.addEventListener('close', gone);
            function gone() {
                if (!element.isConnected) return;
                body.replaceChildren();
                element.remove();
                if (dialog === sheet) dialog = null;
                [page.style.overflow, page.style.paddingRight] = before;
                const target = opener && opener.isConnected ? opener : (openerKey && root.querySelector('[data-key="' + CSS.escape(openerKey) + '"]')) || root.querySelector('.mp-title');
                if (target) target.focus({ preventScroll: true });
            }
            let pressed = null;
            element.addEventListener('pointerdown', (event) => { pressed = event.target; });
            element.addEventListener('click', (event) => {
                // Outside click closes, unless something was typed.
                if (event.target === element && pressed === element && !sheet.dirty) close();
            });
            element.addEventListener('keydown', (event) => {
                if (event.key !== 'Tab') return;
                const items = Array.from(element.querySelectorAll('a[href],button,input,select,textarea,summary')).filter((item) => !item.disabled && item.getClientRects().length > 0);
                if (items.length === 0) return;
                const first = items[0];
                const last = items[items.length - 1];
                const active = document.activeElement;
                if (event.shiftKey && (active === first || !items.includes(active))) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && active === last) { event.preventDefault(); first.focus(); }
            });
            root.appendChild(element);
            dialog = sheet;
            page.style.overflow = 'hidden';
            if (gap > 0) page.style.paddingRight = gap + 'px';
            element.showModal();
            draw();
            return sheet;
        }

        /** In-page confirmation; with `word` the button waits until it is typed out. */
        function confirmView(o) {
            return (sheet) => {
                const children = (Array.isArray(o.text) ? o.text : [o.text]).map((text) => h('p', { class: 'mp-text' }, text));
                let typed = null;
                if (o.word) {
                    typed = plainInput({ inputmode: /^\d+$/.test(o.word) ? 'numeric' : null });
                    children.push(field(o.wordLabel || 'Onaylamak için yazın: ' + o.word, typed));
                }
                const built = form(children, o.label, () => o.run(sheet), { danger: o.danger !== false, busy: o.busy || 'İşleniyor…', disabled: !!o.word });
                if (typed) typed.addEventListener('input', () => { built.main.disabled = typed.value.trim().toLowerCase() !== o.word.toLowerCase(); });
                return { title: o.title, subtitle: o.subtitle, content: built.node };
            };
        }

        /** Password handed over once: visible until the sheet closes. */
        function secretsView(title, lines, items) {
            return () => ({
                title,
                content: [
                    lines.map((text) => h('p', { class: 'mp-text' }, text)),
                    group(items.map((item) => h('div', { class: 'mp-row mp-row--fact' },
                        h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-hint' }, item.address),
                            item.password ? h('code', { class: 'mp-code' }, item.password) : h('span', { class: 'mp-row-title is-danger' }, item.message)),
                        item.password ? copyButton(item.password, 'Şifreyi') : null))),
                    items.filter((item) => item.password).length > 1
                        ? button('Hepsini kopyala', () => copyText(items.filter((item) => item.password).map((item) => item.address + '\t' + item.password).join('\n')), 'main') : null,
                    note('Bu pencere kapanınca şifre bir daha gösterilmez.'),
                ],
            });
        }

        // ── Shell ───────────────────────────────────────────────────────

        const main = h('div', { class: 'mp-main' });
        const nav = h('div', { class: 'mp-nav' });
        const heading = opts.header ? 'h1' : 'h2';

        function drawNav() {
            const tabs = Object.keys(PAGES).filter((key) => PAGES[key].tab);
            const tabsNode = h('nav', { class: 'mp-tabs', 'aria-label': 'E-posta' }, tabs.map((key) => navLink(key, PAGES[key].tab, 'mp-tab')));
            const account = opts.header ? (opts.header.account || {}) : null;
            const menuId = uid('m');
            const initial = account ? (Array.from(String(account.name || account.email || '').trim())[0] || '?').toLocaleUpperCase('tr') : null;
            const toggle = h('button', {
                type: 'button', class: account ? 'mp-avatar' : 'mp-iconbtn', 'aria-label': account ? 'Hesap' : 'Diğer', title: account ? 'Hesap' : 'Diğer',
                'aria-expanded': 'false', 'aria-controls': menuId, onclick: () => setMenu(menu.hidden),
            }, account ? initial : icon('more'));
            const extra = Object.keys(PAGES).filter((key) => !PAGES[key].tab && pageAllowed(key));
            const menu = h('div', { class: 'mp-menu', id: menuId, hidden: true },
                account && (account.name || account.email) ? h('div', { class: 'mp-menu-who' }, h('strong', {}, account.name || account.email), account.name && account.email ? h('span', {}, account.email) : null) : null,
                extra.map((key) => navLink(key, PAGES[key].title, 'mp-menu-item')),
                h('button', { type: 'button', class: 'mp-menu-item', onclick: () => { setMenu(false); openSheet(clientView(null)); } }, 'Telefon ve bilgisayar kurulumu'),
                opts.header ? (opts.header.links || []).map((item) => (safeUrl(item.url) ? h('a', { class: 'mp-menu-item', href: safeUrl(item.url) }, item.label) : null)) : null,
                opts.header && urls.logout ? h('form', { method: 'post', action: safeUrl(urls.logout), class: 'mp-menu-out' },
                    h('input', { type: 'hidden', name: '_token', value: opts.csrf }), h('button', { type: 'submit', class: 'mp-menu-item' }, 'Çıkış yap')) : null);

            function setMenu(open) {
                menu.hidden = !open;
                toggle.setAttribute('aria-expanded', String(open));
                if (open) (menu.querySelector('.mp-menu-item') || toggle).focus();
            }
            listen(document, 'pointerdown', (event) => { if (!menu.hidden && !menu.contains(event.target) && !toggle.contains(event.target)) setMenu(false); });
            nav.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !menu.hidden) { setMenu(false); toggle.focus(); }
                if (menu.hidden || !['ArrowDown', 'ArrowUp'].includes(event.key)) return;
                const items = Array.from(menu.querySelectorAll('.mp-menu-item'));
                event.preventDefault();
                items[(items.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
            });
            nav.addEventListener('click', (event) => { if (event.target.closest('[data-page]')) setMenu(false); });

            append(nav, h('div', { class: 'mp-nav-in' + (opts.header ? '' : ' mp-nav-in--plain') },
                opts.header ? h('strong', { class: 'mp-brand' }, opts.header.title) : null, tabsNode, h('div', { class: 'mp-account' }, toggle, menu)));
        }

        function navLink(key, label, className) {
            const go_ = (event) => {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.button) return;
                event.preventDefault();
                go(key);
            };
            const href = urls.pages[key] ? safeUrl(urls.pages[key]) : null;
            return href ? h('a', { class: className, href, 'data-page': key, onclick: go_ }, label)
                : h('button', { type: 'button', class: className, 'data-page': key, onclick: go_ }, label);
        }

        function markNav() {
            nav.querySelectorAll('[data-page]').forEach((item) => {
                if (item.dataset.page === page) item.setAttribute('aria-current', 'page');
                else item.removeAttribute('aria-current');
            });
        }

        function go(next, silent) {
            if (!pageAllowed(next)) return;
            if (dialog) dialog.close();
            page = next;
            moved = true;
            selected = null;
            if (!silent && urls.pages[next]) window.history.pushState({ mailPanel: next }, '', urls.pages[next]);
            if (!silent && next === 'kutular') syncUrl();
            render();
            const title = main.querySelector('.mp-title');
            if (title) title.focus({ preventScroll: true });
            window.scrollTo(0, 0);
        }

        /** Title, what it covers, and the page's one action. */
        function pageHead(subtitle, action, reason) {
            return h('div', { class: 'mp-head' },
                h('div', { class: 'mp-head-text' }, h(heading, { class: 'mp-title', tabindex: '-1' }, PAGES[page].title), subtitle ? h('p', { class: 'mp-sub' }, subtitle) : null),
                action ? h('div', { class: 'mp-head-action' }, action, reason || null) : null);
        }

        const RENDER = {
            kutular: { read: ['overview', 'mailboxes'], draw: drawMailboxes },
            yonlendirmeler: { read: ['overview', 'aliases', 'mailboxes'], draw: drawForwards },
            guvenlik: { read: ['security'], draw: drawSecurity },
            'alan-adlari': { read: ['overview'], draw: drawDomains },
            tasima: { read: ['migrations', 'mailboxes'], draw: drawMigrations },
            paket: { read: ['billing'], draw: drawBilling },
        };

        /** Draws the page: at once from what is known, otherwise a skeleton first. */
        async function render(quiet) {
            const token = ++drawToken;
            const spec = RENDER[page];
            markNav();
            if (opts.header) document.title = PAGES[page].title + ' · ' + opts.header.title;
            if (!quiet) main.replaceChildren(pageHead(), skeleton(4));
            try {
                const data = await Promise.all(spec.read.map(read));
                if (token !== drawToken) return;
                const key = main.contains(document.activeElement) ? document.activeElement.getAttribute('data-key') : null;
                main.replaceChildren();
                append(main, spec.draw(...data));
                if (key) {
                    const target = main.querySelector('[data-key="' + CSS.escape(key) + '"]');
                    if (target) target.focus({ preventScroll: true });
                } else if (moved && !dialog && document.activeElement === document.body) {
                    main.querySelector('.mp-title').focus({ preventScroll: true });
                }
                moved = false;
            } catch (error) {
                if (token !== drawToken) return;
                if (!(error instanceof PanelError)) window.console.error(error);
                main.replaceChildren(pageHead(), errorState(error, () => render()));
            }
        }

        /** After a write: read again what changed and draw in place. */
        function refresh(...names) {
            forget(...names);
            return render(true);
        }

        const need = (name, control) => {
            const value = control.value.trim();
            if (value === '') throw invalid(name + ' zorunlu.', control);
            return value;
        };

        // ── Kutular ─────────────────────────────────────────────────────

        const ownDomains = (overview) => overview.domains.filter((row) => !row.shared);
        const mailDomains = (overview) => overview.domains.filter((row) => row.status !== 'failed').map((row) => row.domain);

        function quotaMax(overview, box) {
            const pack = overview.package;
            const free = pack.storage_mb - overview.usage.storage_allocated_mb + (box ? box.quota_mb : 0);
            const shared = box && overview.domains.some((row) => row.shared && row.domain === box.domain);
            return shared ? pack.mailbox_max_quota_mb : Math.min(pack.mailbox_max_quota_mb, free);
        }

        /** Why no mailbox can be added, or null. */
        function createBlocked(overview) {
            if (mailDomains(overview).length === 0) return ['Önce bir alan adı eklenmeli.', 'alan-adlari', 'Alan adları'];
            if (overview.domains.some((row) => row.shared)) return null;
            if (overview.usage.mailboxes >= overview.package.mailbox_limit) return ['Paketinizdeki ' + number(overview.package.mailbox_limit) + ' kutunun tamamı kullanılıyor.', 'paket', 'Paketi yükselt'];
            if (quotaMax(overview) < 1) return ['Paketin alanı kutulara dağıtıldı. Bir kutunun alanını küçültün ya da paketi yükseltin.', 'paket', 'Paketi yükselt'];
            return null;
        }

        function filterMailboxes(rows) {
            const needle = fold(boxes.q.trim());
            const sign = boxes.dir === 'desc' ? -1 : 1;
            const text = (a, b) => a.localeCompare(b, 'tr');
            const by = {
                address: (a, b) => text(a.address, b.address),
                name: (a, b) => text(a.name, b.name),
                quota: (a, b) => a.quota_mb - b.quota_mb,
                usage: (a, b) => a.percent - b.percent || a.used_bytes - b.used_bytes,
                status: (a, b) => Number(b.active) - Number(a.active),
                last_login: (a, b) => (Date.parse(a.last_login_at || '') || 0) - (Date.parse(b.last_login_at || '') || 0),
            }[boxes.sort];
            const star = (row) => (urls.favorites && favorites.has(row.address) ? 1 : 0);
            return rows.filter((row) => (needle === '' || fold(row.address + ' ' + row.name).includes(needle))
                && (boxes.domain === '' || row.domain === boxes.domain)
                && (boxes.status === '' || row.active === (boxes.status === 'active'))
                && (!boxes.full || row.percent >= ALMOST_FULL)
                && (!boxes.favorites || favorites.has(row.address))
                && (!boxes.pending || row.must_change_password))
                .sort((a, b) => star(b) - star(a) || sign * by(a, b) || text(a.address, b.address));
        }

        const boxFilters = () => boxes.domain !== '' || boxes.status !== '' || boxes.full || boxes.favorites || boxes.pending;

        /** Keeps search and filters in the address bar (only where the panel owns it). */
        function syncUrl() {
            if (!urls.pages.kutular || page !== 'kutular') return;
            const url = new URL(window.location.href);
            const values = {
                q: boxes.q.trim(), sort: boxes.sort === 'address' ? '' : boxes.sort, dir: boxes.dir === 'desc' ? 'desc' : '', domain: boxes.domain, status: boxes.status,
                full: boxes.full ? '1' : '', favorites: boxes.favorites ? '1' : '', pending: boxes.pending ? '1' : '',
            };
            Object.entries(values).forEach(([key, value]) => (value ? url.searchParams.set(key, value) : url.searchParams.delete(key)));
            window.history.replaceState({ mailPanel: page }, '', url);
        }

        function readUrl() {
            const query = new URLSearchParams(window.location.search);
            const pick = (key, allowed) => (allowed.includes(query.get(key)) ? query.get(key) : null);
            boxes.q = (query.get('q') || '').slice(0, 200);
            boxes.sort = pick('sort', ['name', 'quota', 'usage', 'status', 'last_login']) || 'address';
            boxes.dir = pick('dir', ['desc']) || 'asc';
            boxes.domain = query.get('domain') || '';
            boxes.status = pick('status', ['active', 'inactive']) || '';
            ['full', 'favorites', 'pending'].forEach((key) => { boxes[key] = query.get(key) === '1'; });
        }

        function toolbar(o) {
            const search = h('input', {
                type: 'search', class: 'mp-search', placeholder: o.placeholder, 'aria-label': o.placeholder, value: o.value, 'data-key': 'search',
                autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', oninput: (event) => o.onsearch(event.target.value),
            });
            return h('div', { class: 'mp-tools' }, h('div', { class: 'mp-searchbox' }, icon('search'), search), o.buttons);
        }
        const filterButton = (label, on, onclick) => iconButton('filter', on ? label + ' (açık)' : label, onclick, { class: 'mp-iconbtn' + (on ? ' has-dot' : ''), 'data-key': 'filter', 'aria-haspopup': 'dialog' });

        function banners(overview) {
            const out = [];
            const say = (tone, text, target, label) => out.push(h('div', { class: 'mp-banner mp-banner--' + tone, role: 'status' }, h('p', {}, text), target && pageAllowed(target) ? link(label, () => go(target)) : null));
            const plan = overview.subscription;
            if (plan && plan.status === 'expired') say('danger', 'Paketinizin süresi doldu. Kutular ve e-postalar silinmez; yeni kutu açmak için paket seçin.', 'paket', 'Paket seç');
            if (plan && plan.status === 'grace') say('warn', 'Paketinizin süresi ' + dateText(plan.period_end) + ' tarihinde doldu.' + (plan.grace_ends_at ? ' Ek süre ' + dateText(plan.grace_ends_at) + ' tarihinde biter.' : ''), 'paket', 'Yenile');
            if (plan && plan.status === 'active' && plan.period_end) {
                const days = Math.ceil((Date.parse(plan.period_end) - Date.now()) / 86400000);
                if (days >= 0 && days <= 7) say('warn', 'Paketiniz ' + dateText(plan.period_end) + ' tarihinde sona eriyor.', 'paket', 'Yenile');
            }
            if (overview.over_limit) say('warn', 'Kullanımınız paket sınırlarını aşıyor. Kutular çalışmaya devam eder; yeni kutu ya da yönlendirme eklenemez.', 'paket', 'Paketi yükselt');
            ownDomains(overview).filter((row) => !row.mx_active).slice(0, 2).forEach((row) => say('info', row.domain + ' adresine gelen e-postalar henüz bu kutulara düşmüyor.', 'alan-adlari', 'Alan adları'));
            return out;
        }

        function drawMailboxes(overview, data) {
            const all = data.mailboxes;
            const own = ownDomains(overview);
            const blocked = createBlocked(overview);
            const reasonId = uid('why');
            const add = has.manage ? button('Kutu ekle', () => openSheet(createView(overview)), 'primary', { disabled: !!blocked, 'aria-describedby': blocked ? reasonId : null, 'data-key': 'add' }) : null;
            const reason = add && blocked ? h('p', { class: 'mp-reason', id: reasonId }, blocked[0], ' ', pageAllowed(blocked[1]) ? link(blocked[2], () => go(blocked[1])) : null) : null;
            const list = h('div', { class: 'mp-list' });
            const bar = h('div', { class: 'mp-bulk', role: 'region', 'aria-label': 'Seçilen kutular', hidden: true });
            const showTools = all.length >= TOOLS_FROM;
            let visible = [];

            const drawBar = () => {
                bar.hidden = !selected;
                if (!selected) return;
                const allOn = visible.length > 0 && visible.every((row) => selected.has(row.address));
                bar.replaceChildren(
                    h('span', { class: 'mp-bulk-count', 'aria-live': 'polite' }, selected.size + ' seçili'),
                    link(allOn ? 'Seçimi temizle' : 'Tümünü seç', () => { visible.forEach((row) => (allOn ? selected.delete(row.address) : selected.add(row.address))); drawList(); }, { 'data-key': 'all' }),
                    button('İşlemler', () => openSheet(bulkView(overview, Array.from(selected))), 'primary', { disabled: selected.size === 0, 'data-key': 'bulk' }),
                    iconButton('close', 'Seçimi kapat', () => { selected = null; refreshTools(); drawList(); }));
            };
            const drawList = () => {
                const key = list.contains(document.activeElement) || bar.contains(document.activeElement) ? document.activeElement.getAttribute('data-key') : null;
                visible = filterMailboxes(all);
                if (selected) selected = new Set(visible.map((row) => row.address).filter((address) => selected.has(address)));
                list.replaceChildren(visible.length > 0
                    ? h('div', { class: 'mp-group' }, visible.map((row) => mailboxRow(overview, row, drawList)))
                    : all.length > 0
                        ? empty('Sonuç bulunamadı', null, button('Süzgeçleri temizle', () => { Object.assign(boxes, { q: '', domain: '', status: '', full: false, favorites: false, pending: false }); syncUrl(); render(true); }))
                        : empty('Henüz posta kutusu yok', has.manage && !blocked ? 'info ya da satis gibi ilk adresinizi “Kutu ekle” ile açın.' : null));
                drawBar();
                if (key) {
                    const target = main.querySelector('[data-key="' + CSS.escape(key) + '"]');
                    if (target) target.focus({ preventScroll: true });
                }
            };
            const tools = h('div', { hidden: !showTools });
            const refreshTools = () => tools.replaceChildren(toolbar({
                placeholder: 'Adres ya da ad ara', value: boxes.q,
                onsearch: (value) => { boxes.q = value; syncUrl(); drawList(); },
                buttons: [
                    filterButton('Sırala ve süz', boxFilters(), () => openSheet(mailboxFilterView(all, () => { syncUrl(); refreshTools(); drawList(); }))),
                    has.manage ? iconButton('select', 'Kutu seç', () => { selected = selected ? null : new Set(); refreshTools(); drawList(); }, { 'aria-pressed': String(!!selected), 'data-key': 'select' }) : null,
                ],
            }));
            if (showTools) refreshTools(); else selected = null;
            drawList();

            const pack = overview.package;
            const used = overview.usage;
            const spread = used.storage_allocated_mb <= 0 ? sizeMb(pack.storage_mb) + ' alan boş' : used.storage_allocated_mb >= pack.storage_mb ? sizeMb(pack.storage_mb) + ' alanın tamamı dağıtıldı' : sizeMb(pack.storage_mb) + ' alanın ' + sizeMb(used.storage_allocated_mb) + '’ı dağıtıldı';
            return [
                pageHead(own.length === 1 ? own[0].domain : own.length + ' alan adı', add, reason), banners(overview), tools, list,
                h('div', { class: 'mp-foot' }, h('span', {}, number(used.mailboxes) + ' / ' + number(pack.mailbox_limit) + ' kutu, ' + spread), outLink('Webmail’i aç', overview.webmail_url)),
                bar,
            ];
        }

        function mailboxRow(overview, box, redraw) {
            const state = [box.name, box.active ? null : 'Kapalı', box.must_change_password ? 'Şifresini değiştirecek' : null].filter(Boolean).join(' · ');
            const picked = selected && selected.has(box.address);
            const open = () => {
                if (!selected) { openSheet(mailboxView(overview, box.address)); return; }
                if (picked) selected.delete(box.address); else selected.add(box.address);
                redraw();
            };
            return h('div', { class: 'mp-box' + (box.active ? '' : ' is-off') + (selected ? ' is-picking' : '') },
                selected ? h('span', { class: 'mp-pick' + (picked ? ' is-on' : ''), 'aria-hidden': 'true' })
                    : urls.favorites ? iconButton('star', (favorites.has(box.address) ? 'Favorilerden çıkar: ' : 'Favorilere ekle: ') + box.address, () => toggleFavorite(box.address, redraw),
                        { class: 'mp-iconbtn mp-star' + (favorites.has(box.address) ? ' is-on' : ''), 'aria-pressed': String(favorites.has(box.address)), 'data-key': 'star:' + box.address }) : null,
                h('button', { type: 'button', class: 'mp-box-open', onclick: open, 'data-key': 'box:' + box.address, 'aria-haspopup': selected ? null : 'dialog', role: selected ? 'checkbox' : null, 'aria-checked': selected ? String(!!picked) : null },
                    h('span', { class: 'mp-box-address' }, box.address), h('span', { class: 'mp-box-name' }, state)),
                h('span', { class: 'mp-box-login' }, box.last_login_at ? 'Son giriş ' + dateText(box.last_login_at) : 'Henüz giriş yok'),
                h('span', { class: 'mp-box-usage' }, meter(box.quota_mb ? box.percent : 0, box.address + ' doluluğu'), h('span', { class: box.quota_mb && box.percent >= 90 ? 'is-danger' : null }, usageText(box))),
                selected ? null : icon('chevron', 14));
        }

        async function toggleFavorite(address, redraw) {
            const on = !favorites.has(address);
            const apply = (value) => { if (value) favorites.add(address); else favorites.delete(address); redraw(); };
            apply(on);
            try {
                await request('PUT', urls.favorites, { address, favorite: on });
            } catch (error) {
                apply(!on);
                toast(error.message);
            }
        }

        function mailboxFilterView(all, changed) {
            return (sheet) => {
                const domains = Array.from(new Set(all.map((row) => row.domain))).sort();
                const set = (key, value) => { boxes[key] = value; changed(); };
                const flag = (key, label) => { const row = switchRow(label, boxes[key]); row.control.addEventListener('change', () => set(key, row.control.checked)); return row.node; };
                const pick = (key, label, items) => field(label, select(items, boxes[key], { onchange: (event) => set(key, event.target.value) }));
                return {
                    title: 'Sırala ve süz',
                    content: [
                        h('div', { class: 'mp-pair' },
                            pick('sort', 'Sırala', [['address', 'Adres'], ['name', 'Ad'], ['quota', 'Alan'], ['usage', 'Doluluk'], ['status', 'Durum'], ['last_login', 'Son giriş']]),
                            pick('dir', 'Yön', [['asc', 'Artan'], ['desc', 'Azalan']])),
                        h('div', { class: domains.length > 1 ? 'mp-pair' : null },
                            pick('status', 'Durum', [['', 'Tümü'], ['active', 'Açık'], ['inactive', 'Kapalı']]),
                            domains.length > 1 ? pick('domain', 'Alan adı', [['', 'Tümü']].concat(domains.map((name) => [name, name]))) : null),
                        group(flag('full', '%' + ALMOST_FULL + ' ve üzeri dolu'), urls.favorites ? flag('favorites', 'Yalnız favoriler') : null, flag('pending', 'Şifresini değiştirecek olanlar')),
                        button('Tamam', sheet.close, 'main'),
                    ],
                };
            };
        }

        // The sheet always reads the row from the cached list, so it shows the last saved state.
        let boxIndex = new Map();
        async function reloadMailboxes() {
            await refresh('mailboxes', 'overview');
            await indexMailboxes().catch(() => {});
        }
        async function indexMailboxes() {
            boxIndex = new Map((await read('mailboxes')).mailboxes.map((row) => [row.address, row]));
        }

        function mailboxView(overview, address) {
            return (sheet) => ({
                title: address,
                subtitle: (boxIndex.get(address) || {}).name || null,
                content: loaded(async () => { overview = await read('overview'); await indexMailboxes(); }, () => {
                    const box = boxIndex.get(address);
                    if (!box) return empty('Bu kutu artık yok', null, button('Kapat', sheet.close));
                    const max = Math.max(quotaMax(overview, box), box.quota_mb, 1);
                    const alert = alertBox();
                    const parts = [];
                    if (has.manage) {
                        const warn = h('p', { class: 'mp-note is-danger', hidden: true, role: 'status' }, 'Kullanılan alandan küçük: bu kutu yeni e-posta alamaz.');
                        const quota = quotaField('Kutu alanı', box.quota_mb, max, (value) => {
                            saver.main.disabled = value === box.quota_mb;
                            warn.hidden = value * MB >= box.used_bytes;
                        });
                        const limited = max <= box.quota_mb && box.quota_mb < overview.package.mailbox_max_quota_mb;
                        const saver = form([
                            quota.node,
                            note((limited ? 'Paketinizde dağıtılacak boş alan kalmadı. ' : 'En fazla ' + sizeMb(max) + ' verilebilir. ') + (box.used_bytes > 0 ? sizeBytes(box.used_bytes) + ' kullanılıyor.' : 'Kutu boş.')),
                            warn,
                        ], 'Kaydet', async () => {
                            await call('mailboxUpdate', { address }, { quota_mb: quota.value });
                            await reloadMailboxes();
                            sheet.redraw();
                            toast('Kutu alanı kaydedildi');
                        }, { disabled: true });
                        parts.push(caption('Alan'), saver.node);
                    } else {
                        parts.push(group(factRow('Alan', usageText(box)), factRow('Durum', box.active ? 'Açık' : 'Kapalı'), factRow('Son giriş', dateText(box.last_login_at, true) || 'Henüz yok')));
                    }
                    if (has.manage && has.passwordLink) {
                        const row = navRow('Şifre yenileme bağlantısı oluştur', () => act(row, alert, async () => {
                            const made = await call('passwordLink', { address });
                            sheet.push(linkView(address, made));
                        }), { tone: 'accent' });
                        parts.push(caption('Şifre'), group(row), note('Bağlantıyı açan kişi kendi şifresini belirler. Şifreyi siz görmezsiniz.'));
                    }
                    parts.push(alert);
                    parts.push(h('div', { class: 'mp-gap' }), group(
                        has.manage && has.webmail && box.active ? navRow('Webmail’e gir', (event) => webmail(event.currentTarget, alert, address), { icon: 'external' }) : null,
                        navRow('Telefon ve bilgisayar kurulumu', () => sheet.push(clientView(address))),
                        has.manage ? navRow('Diğer ayarlar', () => sheet.push(mailboxMoreView(address)), { hint: 'Ad, şifre, otomatik yanıt, spam filtresi, silme' }) : null));
                    return parts;
                }, 3),
            });
        }

        function webmail(control, alert, address) {
            // The tab has to open inside the click; the one-time address follows.
            const tab = window.open('', '_blank');
            if (tab) tab.opener = null;
            return act(control, alert, async () => {
                try {
                    const url = safeUrl((await call('webmailLogin', { address })).url);
                    if (!url) throw new PanelError('api', 'Webmail adresi alınamadı.');
                    if (tab) tab.location.replace(url);
                    else window.location.assign(url);
                } catch (error) {
                    if (tab) tab.close();
                    throw error;
                }
            });
        }

        function linkView(address, made, title) {
            return () => {
                const url = safeUrl(made.url) || '';
                const share = typeof navigator.share === 'function';
                return {
                    title: title || 'Şifre yenileme bağlantısı',
                    content: [
                        group(h('div', { class: 'mp-row mp-row--fact' }, h('code', { class: 'mp-url' }, url.replace(/^https?:\/\//, '')), share ? link('Kopyala', () => copyText(url)) : null)),
                        note(address + ' için. Bir kez kullanılır, 24 saat geçerlidir. Yeni bağlantı oluşturursanız bu geçersiz olur.'),
                        share ? button('Paylaş', () => navigator.share({ title: 'Şifre bağlantısı', text: address + ' için şifre belirleme bağlantısı', url }).catch((error) => {
                            if (error.name !== 'AbortError') copyText(url);
                        }), 'main') : button('Bağlantıyı kopyala', () => copyText(url), 'main'),
                    ],
                };
            };
        }

        function mailboxMoreView(address) {
            return (sheet) => {
                const box = boxIndex.get(address);
                if (!box) return { title: 'Diğer ayarlar', content: empty('Bu kutu artık yok') };
                return {
                    title: 'Diğer ayarlar',
                    subtitle: address,
                    content: [
                        group(
                            navRow('Ad ve durum', () => sheet.push(editView(address)), { value: box.active ? 'Açık' : 'Kapalı' }),
                            navRow('Şifreyi elle belirle', () => sheet.push(passwordView(address))),
                            navRow('Otomatik yanıt', () => sheet.push(autoreplyView(address))),
                            navRow('Spam filtresi', () => sheet.push(spamView(address)))),
                        h('div', { class: 'mp-gap' }),
                        canRemove ? group(navRow('Kutuyu sil', () => sheet.push(deleteView(address)), { tone: 'danger' })) : null,
                        note('Son giriş: ' + (dateText(box.last_login_at, true) || 'henüz yok') + '. ' + number(box.messages) + ' ileti' + (box.created_at ? ', ' + dateText(box.created_at) + ' tarihinde açıldı.' : '.')),
                    ],
                };
            };
        }

        function editView(address) {
            return (sheet) => {
                const box = boxIndex.get(address);
                const name = input({ value: box.name, maxlength: 120, autocomplete: 'off' });
                const active = switchRow('Kutu açık', box.active, 'Kapalı kutuya giriş yapılamaz ve yeni e-posta gelmez. İçindekiler silinmez.');
                const force = switchRow('Şifresini değiştirsin', box.must_change_password, 'Webmail’e sonraki girişte yeni şifre belirlemesi istenir.');
                return {
                    title: 'Ad ve durum', subtitle: address,
                    content: form([field('Görünen ad', name, 'Alıcıların gördüğü ad, ör. Satış Ekibi.'), group(active.node, force.node)], 'Kaydet', async () => {
                        const change = {};
                        if (name.value.trim() !== box.name) change.name = name.value.trim();
                        if (active.control.checked !== box.active) change.active = active.control.checked;
                        if (force.control.checked !== box.must_change_password) change.force_password_change = force.control.checked;
                        if (Object.keys(change).length > 0) {
                            await call('mailboxUpdate', { address }, change);
                            await reloadMailboxes();
                        }
                        sheet.back();
                        toast('Kaydedildi');
                    }).node,
                };
            };
        }

        const DEVICES = 'Bu kutuya bağlı telefon ve bilgisayarlarda da şifrenin güncellenmesi gerekir.';

        function passwordView(address) {
            return (sheet) => {
                const password = passwordField('Yeni şifre');
                const force = switchRow('İlk girişte şifresini değiştirsin', true, 'Webmail’e girince yeni şifre belirlemesi istenir.');
                return {
                    title: 'Şifre belirle', subtitle: address,
                    content: form([password.node, group(force.node), note('Eski şifre hemen geçersiz olur. ' + DEVICES)], 'Şifreyi değiştir', async () => {
                        const value = password.read();
                        await call('mailboxUpdate', { address }, { password: value, force_password_change: force.control.checked });
                        await reloadMailboxes();
                        sheet.replace(secretsView('Şifre değişti', ['Şifreyi kutuyu kullanan kişiye iletin.'], [{ address, password: value }]));
                    }).node,
                };
            };
        }

        const deleteView = (address) => confirmView({
            title: 'Kutuyu sil', subtitle: address,
            text: ['Kutudaki bütün e-postalar kalıcı olarak silinir. Geri alınamaz.', 'E-postalar kalsın istiyorsanız kutuyu silmek yerine kapatın.'],
            word: address, label: 'Kutuyu sil', busy: 'Siliniyor…',
            run: async (sheet) => {
                await call('mailboxDelete', { address });
                favorites.delete(address);
                await reloadMailboxes();
                forget('aliases', 'collector');
                sheet.close();
                toast(address + ' silindi');
            },
        });

        function createView(overview) {
            return (sheet) => {
                const domains = mailDomains(overview);
                const local = plainInput({ maxlength: 64, inputmode: 'email', placeholder: 'ör. satis', oninput: () => {
                    const at = local.value.indexOf('@');
                    if (at >= 0) {
                        const typed = local.value.slice(at + 1).toLowerCase();
                        if (domains.includes(typed) && domains.length > 1) domain.value = typed;
                        local.value = local.value.slice(0, at);
                    }
                } });
                const domain = select(domains.map((name) => [name, '@' + name]), (ownDomains(overview).find((row) => row.is_primary) || {}).domain || domains[0], { 'aria-label': 'Alan adı' });
                h('div', { class: 'mp-control mp-control--address' }, local, domains.length > 1 ? domain : h('span', { class: 'mp-suffix' }, '@' + domains[0]));
                const name = input({ maxlength: 120, autocomplete: 'off', placeholder: 'ör. Satış Ekibi' });
                const max = Math.max(1, overview.domains.some((row) => row.shared) ? overview.package.mailbox_max_quota_mb : quotaMax(overview));
                const quota = quotaField('Kutu alanı', Math.min(max, 2048), max);
                const password = passwordField('Şifre');
                const manual = h('div', { hidden: has.passwordLink }, h('div', { class: 'mp-gap' }), password.node, note('Şifre kutu açılınca bir kez gösterilir; kutuyu kullanan kişiye siz iletirsiniz.'));
                const how = has.passwordLink ? choices('Şifre', [
                    ['link', 'Kişi kendisi belirlesin', 'Size bir bağlantı verilir; onu iletirsiniz.'],
                    ['manual', 'Şifreyi ben belirleyeyim'],
                ], 'link', (value) => { manual.hidden = value !== 'manual'; }) : null;
                return {
                    title: 'Yeni posta kutusu',
                    content: form([
                        field('Adres', local), field('Görünen ad', name, 'İsteğe bağlı. Alıcıların gördüğü ad.'), quota.node, note('En fazla ' + sizeMb(max) + ' verilebilir.'),
                        how ? caption('Şifre') : null, how ? how.node : null, manual,
                    ], 'Kutuyu aç', async () => {
                        const part = need('Adres', local).toLowerCase();
                        if (!LOCAL_PART.test(part)) throw invalid('Adreste yalnız küçük harf, rakam, nokta, tire ve alt çizgi olabilir; Türkçe harf ve boşluk olmaz.', local);
                        const byLink = !!how && how.value === 'link';
                        const value = byLink ? generatePassword() : password.read();
                        const address = part + '@' + (domains.length > 1 ? domain.value : domains[0]);
                        await call('mailboxCreate', {}, { local_part: part, domain: domainOf(address), name: name.value.trim() || null, password: value, quota_mb: quota.value, force_password_change: false });
                        await reloadMailboxes();
                        if (!byLink) {
                            sheet.replace(secretsView('Kutu açıldı', ['Adresi ve şifreyi kutuyu kullanan kişiye iletin.'], [{ address, password: value }]));
                            return;
                        }
                        try {
                            sheet.replace(linkView(address, await call('passwordLink', { address }), 'Kutu açıldı'));
                        } catch (error) {
                            sheet.replace(mailboxView(overview, address));
                            toast('Kutu açıldı ama şifre bağlantısı oluşturulamadı. Bağlantıyı buradan yeniden oluşturun.');
                        }
                    }, { busy: 'Açılıyor…' }).node,
                };
            };
        }

        function autoreplyView(address) {
            return (sheet) => ({
                title: 'Otomatik yanıt', subtitle: address,
                content: loaded(() => call('autoreply', { address }), (state) => {
                    const enabled = switchRow('Otomatik yanıt', state.enabled);
                    const subject = input({ value: state.subject, maxlength: 200, placeholder: 'ör. İzindeyim' });
                    const body = h('textarea', { class: 'mp-input', rows: 5, maxlength: 4000, value: state.body });
                    const starts = input({ type: 'date', value: state.starts_on || '' });
                    const ends = input({ type: 'date', value: state.ends_on || '' });
                    return form([
                        group(enabled.node), h('div', { class: 'mp-gap' }), field('Konu', subject), field('Mesaj', body, 'Aynı kişiye günde en fazla bir kez gönderilir.'),
                        h('div', { class: 'mp-pair' }, field('Başlangıç', starts), field('Bitiş', ends)), note('Tarihler isteğe bağlıdır; boşsa siz kapatana kadar sürer.'),
                    ], 'Kaydet', async () => {
                        const on = enabled.control.checked;
                        if (on) { need('Konu', subject); need('Mesaj', body); }
                        if (starts.value && ends.value && ends.value < starts.value) throw invalid('Bitiş tarihi başlangıçtan önce olamaz.', ends);
                        await call('autoreplySave', { address }, { enabled: on, subject: subject.value.trim(), body: body.value.trim(), starts_on: starts.value || null, ends_on: ends.value || null });
                        sheet.back();
                        toast(on ? 'Otomatik yanıt açıldı' : 'Otomatik yanıt kapalı');
                    }).node;
                }, 4),
            });
        }

        function spamView(address) {
            const levels = [
                ['relaxed', 'Gevşek', 'Yalnız açıkça spam olanlar ayıklanır. Önemli e-postalar spam’e düşüyorsa seçin.'],
                ['normal', 'Normal', 'Çoğu kutu için önerilir.'],
                ['strict', 'Sıkı', 'Şüpheli e-postalar da spam’e gider. Çok spam geliyorsa seçin.'],
            ];
            const lists = [
                ['allow', 'İzin verilenler', 'Bu gönderenlerin e-postaları spam’e düşmez.'],
                ['block', 'Engellenenler', 'Bu gönderenlerin e-postaları kutuya hiç ulaşmaz.'],
            ];
            return () => {
                const alert = alertBox();
                const slot = h('div', {});
                const draw = (state) => {
                    const level = choices('Filtre seviyesi', levels, state.level, (value) => change(() => call('spamSave', { address }, { level: value }), state));
                    slot.replaceChildren(caption('Filtre seviyesi'), level.node);
                    if (state.level === 'custom') append(slot, note('Bu kutuda özel bir eşik tanımlı (spam ' + number(state.score.low, 1) + ', ret ' + number(state.score.high, 1) + '). Seviye seçerseniz onun yerine geçer.'));
                    lists.forEach(([key, title, help]) => {
                        const value = plainInput({ maxlength: 254, placeholder: 'ad@ornek.com ya da ornek.com', 'aria-label': title + ' listesine ekle', 'data-key': 'spam-' + key });
                        append(slot, [caption(title), h('form', {
                            class: 'mp-group', novalidate: true,
                            onsubmit: (event) => {
                                event.preventDefault();
                                if (value.value.trim() !== '') change(() => call('spamAdd', { address, list: key }, { value: value.value.trim() }), null, key);
                            },
                        }, state[key].map((entry) => h('div', { class: 'mp-row mp-row--fact' }, h('span', { class: 'mp-row-main mp-break' }, entry.value),
                            iconButton('minus', 'Listeden çıkar: ' + entry.value, () => change(() => call('spamRemove', { address, list: key, id: entry.id }))))),
                        h('div', { class: 'mp-row mp-row--fact mp-row--add' }, value, h('button', { type: 'submit', class: 'mp-link' }, 'Ekle'))), note(help)]);
                    });
                };
                const change = async (work, back, focusKey) => {
                    slot.setAttribute('aria-busy', 'true');
                    alert.hidden = true;
                    try {
                        draw(await work());
                        if (focusKey) slot.querySelector('[data-key="spam-' + focusKey + '"]').focus();
                        toast('Kaydedildi');
                    } catch (error) {
                        if (back) draw(back);
                        showError(alert, error);
                    } finally {
                        slot.removeAttribute('aria-busy');
                    }
                };
                return { title: 'Spam filtresi', subtitle: address, content: loaded(() => call('spam', { address }), (state) => { draw(state); return [alert, slot]; }, 5) };
            };
        }

        /** Server names and ports for phones and mail programs. */
        function clientView(address) {
            return () => ({
                title: 'Telefon ve bilgisayar kurulumu', subtitle: address,
                content: loaded(() => read('overview'), (overview) => {
                    const server = (title, row) => (row ? [caption(title), group(
                        factRow('Sunucu', row.host, { after: copyButton(row.host, 'Sunucu adını') }), factRow('Port', String(row.port)), factRow('Güvenlik', secureText(row.security)))] : null);
                    const client = overview.client || {};
                    return [
                        group(factRow('Kullanıcı adı', address || 'Tam e-posta adresi', address ? { after: copyButton(address, 'Kullanıcı adını') } : null), factRow('Şifre', 'Kutunun şifresi')),
                        server('Gelen posta (IMAP)', client.imap), server('Giden posta (SMTP)', client.smtp),
                        h('details', { class: 'mp-details' }, h('summary', {}, 'Nasıl kurulur?'),
                            h('h4', {}, 'iPhone ve Android'), h('ol', {}, ['Ayarlar’da Posta (Android’de Gmail uygulaması) bölümünden Hesap ekle, sonra Diğer’i seçin.', 'Ad, tam e-posta adresi ve şifreyi girin; hesap türü olarak IMAP seçin.', 'Gelen ve giden sunucuya yukarıdaki sunucu adını yazın.'].map((text) => h('li', {}, text))),
                            h('h4', {}, 'Outlook ve Thunderbird'), h('ol', {}, ['Hesap ekle’ye e-posta adresinizi yazın; ayarlar çoğu zaman kendiliğinden bulunur.', 'Bulunmazsa elle kurulumda yukarıdaki port ve güvenlik türünü girin.', 'Giden sunucu için kimlik doğrulamayı açık bırakın.'].map((text) => h('li', {}, text)))),
                        h('details', { class: 'mp-details' }, h('summary', {}, 'Diğer sunucu ayarları'), server('Gelen posta (POP3)', client.pop3), server('Giden posta (SMTP, diğer)', client.smtp_alt)),
                        h('p', { class: 'mp-links' }, outLink('Webmail’i aç', overview.webmail_url), outLink('Gelişmiş e-posta ayarları', overview.panel_url)),
                    ];
                }, 5),
            });
        }

        // ── Bulk ────────────────────────────────────────────────────────

        async function bulk(action, addresses, extra) {
            const results = [];
            const passwords = extra && extra.passwords;
            for (let i = 0; i < addresses.length; i += BULK_MAX) {
                const part = addresses.slice(i, i + BULK_MAX);
                const body = Object.assign({ action }, extra);
                if (passwords) body.passwords = passwords.slice(i, i + BULK_MAX);
                else body.addresses = part;
                try {
                    results.push(...(await call('mailboxBulk', {}, body)).results);
                } catch (error) {
                    // Earlier parts are done: report them instead of hiding them behind the error.
                    if (results.length === 0) throw error;
                    part.forEach((address) => results.push({ address, ok: false, message: error.message }));
                }
            }
            return results;
        }

        async function finishBulk(sheet, results, done, passwords) {
            const failed = results.filter((row) => !row.ok);
            selected = null;
            forget('aliases', 'collector');
            await reloadMailboxes();
            if (passwords) {
                const known = new Map(passwords.map((row) => [row.address, row.password]));
                sheet.finish(secretsView('Geçici şifreler', ['Şifreleri kutuları kullanan kişilere iletin.' + (failed.length ? ' ' + failed.length + ' kutunun şifresi değişmedi.' : '')],
                    results.map((row) => ({ address: row.address, password: row.ok ? known.get(row.address) : null, message: row.message }))));
                return;
            }
            if (failed.length === 0) {
                sheet.close();
                toast(results.length + ' kutu ' + done);
                return;
            }
            sheet.finish(() => ({
                title: 'Bazı kutular değişmedi',
                content: [h('p', { class: 'mp-text' }, (results.length - failed.length) + ' kutu ' + done + ', ' + failed.length + ' kutu değişmedi.'),
                    group(failed.map((row) => h('div', { class: 'mp-row mp-row--fact' }, h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, row.address), h('span', { class: 'mp-row-hint is-danger' }, row.message))))),
                    button('Tamam', sheet.close, 'main')],
            }));
        }

        function bulkView(overview, addresses) {
            const count = addresses.length;
            const what = count + ' kutu seçildi';
            return (sheet) => {
                const simple = (action, title, text, label, done, danger) => confirmView({
                    title, subtitle: what, text, label, danger: !!danger, word: danger ? String(count) : null, wordLabel: 'Onaylamak için kutu sayısını yazın: ' + count,
                    run: async (inner) => finishBulk(inner, await bulk(action, addresses), done),
                });
                return {
                    title: 'Toplu işlem', subtitle: what,
                    content: [
                        group(
                            navRow('Geçici şifre ver', () => sheet.push(bulkPasswordView(addresses, what))),
                            navRow('Alanı ayarla', () => sheet.push(bulkQuotaView(overview, addresses, what))),
                            navRow('Aç', () => sheet.push(simple('activate', 'Kutuları aç', 'Seçilen kutular yeniden e-posta alır ve giriş yapılabilir.', 'Kutuları aç', 'açıldı'))),
                            navRow('Kapat', () => sheet.push(simple('deactivate', 'Kutuları kapat', 'Seçilen kutulara giriş yapılamaz ve yeni e-posta gelmez. İçindekiler silinmez.', 'Kutuları kapat', 'kapatıldı')))),
                        h('div', { class: 'mp-gap' }),
                        canRemove ? group(navRow('Kutuları sil', () => sheet.push(simple('delete', 'Kutuları sil', ['Seçilen kutular ve içlerindeki bütün e-postalar kalıcı olarak silinir. Geri alınamaz.', addresses.slice(0, 5).join(', ') + (count > 5 ? ' ve ' + (count - 5) + ' kutu daha' : '')], 'Kutuları sil', 'silindi', true)), { tone: 'danger' })) : null,
                    ],
                };
            };
        }

        function bulkPasswordView(addresses, what) {
            return (sheet) => {
                const password = passwordField('Ortak şifre');
                const same = h('div', { hidden: true }, h('div', { class: 'mp-gap' }), password.node);
                const mode = choices('Şifre', [['each', 'Her kutuya ayrı şifre üret'], ['same', 'Hepsine aynı şifre']], 'each', (value) => { same.hidden = value !== 'same'; });
                const force = switchRow('İlk girişte şifresini değiştirsin', true);
                return {
                    title: 'Geçici şifre ver', subtitle: what,
                    content: form([mode.node, same, h('div', { class: 'mp-gap' }), group(force.node), note('Eski şifreler hemen geçersiz olur. Kutulara bağlı telefon ve bilgisayarlarda da güncellenmesi gerekir.')], 'Şifreleri ver', async () => {
                        const shared = mode.value === 'same' ? password.read() : null;
                        const passwords = addresses.map((address) => ({ address, password: shared || generatePassword() }));
                        await finishBulk(sheet, await bulk('password', addresses, { passwords, force_password_change: force.control.checked }), 'güncellendi', passwords);
                    }).node,
                };
            };
        }

        function bulkQuotaView(overview, addresses, what) {
            return (sheet) => {
                const max = overview.package.mailbox_max_quota_mb;
                const quota = quotaField('Her kutunun alanı', Math.min(max, 1024), max);
                return {
                    title: 'Alanı ayarla', subtitle: what,
                    content: form([quota.node, note('Seçilen kutuların hepsine aynı alan verilir. Alanı küçültmek e-postaları silmez.')], 'Uygula',
                        async () => finishBulk(sheet, await bulk('quota', addresses, { quota_mb: quota.value }), 'güncellendi')).node,
                };
            };
        }

        // ── Yönlendirmeler ──────────────────────────────────────────────

        /** Address inputs that can be added and removed. */
        function targetsField(label, values, suggestions, hint) {
            const listId = uid('l');
            const rows = h('div', { class: 'mp-targets' });
            const add = (value, focus) => {
                const control = plainInput({ type: 'email', inputmode: 'email', maxlength: 254, value: value || '', placeholder: 'ad@ornek.com', list: listId, 'aria-label': label + ' ' + (rows.children.length + 1) });
                const row = h('div', { class: 'mp-control' }, control, iconButton('minus', 'Adresi çıkar', () => {
                    if (rows.children.length > 1) row.remove(); else control.value = '';
                    if (dialog) dialog.dirty = true;
                }));
                rows.appendChild(row);
                if (focus) control.focus();
            };
            (values.length ? values : ['']).forEach((value) => add(value));
            return {
                node: h('div', { class: 'mp-field', role: 'group', 'aria-label': label }, h('span', { class: 'mp-label' }, label), rows,
                    h('datalist', { id: listId }, suggestions.map((value) => h('option', { value }))),
                    link('Adres ekle', () => { if (rows.children.length < 20) add('', true); }), hint ? h('p', { class: 'mp-hint' }, hint) : null),
                read() {
                    const controls = Array.from(rows.querySelectorAll('input')).filter((control) => control.value.trim() !== '');
                    if (controls.length === 0) throw invalid('En az bir hedef adres girin.', rows.querySelector('input'));
                    const bad = controls.find((control) => !EMAIL.test(control.value.trim()));
                    if (bad) throw invalid('Geçerli bir e-posta adresi yazın: ' + bad.value.trim(), bad);
                    return Array.from(new Set(controls.map((control) => control.value.trim().toLowerCase())));
                },
            };
        }

        const forwardKind = (row) => ({ forward: 'Yönlendirme', catchall: 'Tümünü yakala' }[row.kind] || 'Ek adres');

        function drawForwards(overview, data, mailboxData) {
            const addresses = mailboxData.mailboxes.map((row) => row.address);
            const limit = overview.package.alias_limit;
            const used = overview.usage.aliases;
            const full = used >= limit && !overview.domains.some((row) => row.shared);
            const reasonId = uid('why');
            const list = h('div', { class: 'mp-list' });
            const rows = data.aliases.filter((row) => row.kind !== 'catchall');
            const domains = Array.from(new Set(rows.map((row) => domainOf(row.address)))).sort();
            const drawList = () => {
                const needle = fold(forwards.q.trim());
                const shown = rows.filter((row) => (needle === '' || fold(row.address + ' ' + row.goto.join(' ')).includes(needle)) && (forwards.kind === '' || row.kind === forwards.kind)
                    && (forwards.status === '' || row.active === (forwards.status === 'active')) && (forwards.domain === '' || domainOf(row.address) === forwards.domain))
                    .sort((a, b) => a.address.localeCompare(b.address, 'tr'));
                list.replaceChildren(shown.length ? group(shown.map((row) => navRow(row.address, () => openSheet(forwardView(row, addresses)), {
                    key: 'alias:' + row.id, hint: row.goto.filter((target) => target !== row.address).join(', ') || 'Hedef yok', value: row.active ? forwardKind(row) : 'Durduruldu',
                }))) : rows.length ? empty('Sonuç bulunamadı', null, button('Süzgeçleri temizle', () => { Object.assign(forwards, { q: '', kind: '', status: '', domain: '' }); render(true); }))
                    : empty('Henüz yönlendirme yok', 'Bir kutuya ikinci bir adres verebilir ya da gelen e-postaları başka bir adrese iletebilirsiniz.'));
            };
            const tools = h('div', { hidden: rows.length < TOOLS_FROM });
            const refreshTools = () => tools.replaceChildren(toolbar({
                placeholder: 'Adres ya da hedef ara', value: forwards.q, onsearch: (value) => { forwards.q = value; drawList(); },
                buttons: filterButton('Süz', forwards.kind !== '' || forwards.status !== '' || forwards.domain !== '', () => openSheet((sheet) => {
                    const pick = (key, label, items) => field(label, select(items, forwards[key], { onchange: (event) => { forwards[key] = event.target.value; refreshTools(); drawList(); } }));
                    return { title: 'Süz', content: [
                        pick('kind', 'Tür', [['', 'Tümü'], ['alias', 'Ek adres'], ['forward', 'Kutudan yönlendirme']]), pick('status', 'Durum', [['', 'Tümü'], ['active', 'Açık'], ['inactive', 'Durduruldu']]),
                        domains.length > 1 ? pick('domain', 'Alan adı', [['', 'Tümü']].concat(domains.map((name) => [name, name]))) : null, button('Tamam', sheet.close, 'main')] };
                })),
            }));
            refreshTools();
            drawList();
            const add = has.manage ? button('Yönlendirme ekle', () => openSheet(forwardCreateView(overview, addresses)), 'primary', { disabled: full || mailDomains(overview).length === 0, 'aria-describedby': full ? reasonId : null, 'data-key': 'add' }) : null;
            return [
                pageHead(number(used) + ' / ' + number(limit) + ' yönlendirme kullanılıyor', add,
                    add && full ? h('p', { class: 'mp-reason', id: reasonId }, 'Paketinizdeki yönlendirme sınırı doldu. ', pageAllowed('paket') ? link('Paketi yükselt', () => go('paket')) : null) : null),
                tools, list, loaded(() => read('collector'), (state) => collectorSections(state), 2),
            ];
        }

        function collectorSections(state) {
            const canCopy = has.manage && state.mailboxes.length > 1;
            return [
                caption('Karşılığı olmayan adresler'),
                state.domains.length ? group(state.domains.map((row) => {
                    const value = row.catch_all.active ? 'Açık' : 'Kapalı';
                    const hint = row.catch_all.active ? row.catch_all.target + ' adresine iletilir' : 'Böyle bir adrese gelen e-posta geri çevrilir';
                    return row.owned && has.manage ? navRow('@' + row.domain, () => openSheet(catchAllView(row, state.mailboxes)), { key: 'catch:' + row.domain, value, hint }) : factRow('@' + row.domain, value, { hint });
                })) : empty('Alan adı yok'),
                note('Alan adınıza gelen ama kutusu olmayan bir adrese yazılmış e-postalar, örneğin yanlış yazılmış adresler.'),
                caption('Giden kopyalar'),
                state.copies.length ? group(state.copies.map((copy) => {
                    const o = { key: 'copy:' + copy.id, hint: 'Kopyası: ' + copy.target, value: copy.active ? 'Açık' : 'Kapalı' };
                    return has.manage ? navRow(copy.mailbox, () => openSheet(copyView(copy, state.mailboxes)), o) : factRow(copy.mailbox, o.value, o);
                })) : null,
                canCopy ? h('div', { class: state.copies.length ? 'mp-spaced' : null }, group(navRow('Giden kopya ekle', () => openSheet(copyCreateView(state.mailboxes)), { tone: 'accent', key: 'copy-add', icon: 'plus' })))
                    : state.copies.length ? null : group(h('p', { class: 'mp-row mp-row--fact mp-muted' }, 'Kopya yok.')),
                note('Bir kutudan gönderilen her e-postanın kopyası seçtiğiniz kutuya düşer.'),
            ];
        }

        const forwardsChanged = () => refresh('aliases', 'collector', 'overview');

        function forwardCreateView(overview, addresses) {
            return (sheet) => {
                const domains = mailDomains(overview);
                const local = plainInput({ maxlength: 64, inputmode: 'email', placeholder: 'ör. satis', oninput: () => { local.value = local.value.split('@')[0]; } });
                const domain = select(domains.map((name) => [name, '@' + name]), domains[0], { 'aria-label': 'Alan adı' });
                h('div', { class: 'mp-control mp-control--address' }, local, domains.length > 1 ? domain : h('span', { class: 'mp-suffix' }, '@' + domains[0]));
                const alias = field('Yeni adres', local);
                const mailbox = select(addresses.map((value) => [value, value]), addresses[0]);
                const keep = switchRow('Kopyası kutuda kalsın', true);
                const forward = h('div', { hidden: true }, field('Posta kutusu', mailbox), group(keep.node), h('div', { class: 'mp-gap' }));
                const targets = targetsField('Hedef adresler', [], addresses, 'Kendi kutularınız ya da Gmail gibi dış adresler olabilir.');
                const kind = choices('Tür', [
                    ['alias', 'Ek adres', 'Kutu açmadan yeni bir adres. Gelen e-postalar hedefe düşer.'],
                ].concat(addresses.length ? [['forward', 'Kutudan yönlendirme', 'Var olan bir kutuya gelenler başka adrese de gider.']] : []), 'alias', (value) => { alias.hidden = value !== 'alias'; forward.hidden = value !== 'forward'; });
                return {
                    title: 'Yeni yönlendirme',
                    content: form([kind.node, h('div', { class: 'mp-gap' }), alias, forward, targets.node], 'Ekle', async () => {
                        let address;
                        if (kind.value === 'alias') {
                            const part = need('Adres', local).toLowerCase();
                            if (!LOCAL_PART.test(part)) throw invalid('Adreste yalnız küçük harf, rakam, nokta, tire ve alt çizgi olabilir.', local);
                            address = part + '@' + (domains.length > 1 ? domain.value : domains[0]);
                        } else address = mailbox.value;
                        let goto = targets.read();
                        if (kind.value === 'forward') goto = goto.filter((value) => value !== address).concat(keep.control.checked ? [address] : []);
                        await call('aliasCreate', {}, { address, goto });
                        await forwardsChanged();
                        sheet.close();
                        toast('Yönlendirme eklendi');
                    }, { busy: 'Ekleniyor…' }).node,
                };
            };
        }

        function forwardView(row, addresses) {
            return (sheet) => {
                if (!has.manage) return { title: row.address, subtitle: forwardKind(row), content: group(row.goto.map((target) => factRow(target, ''))) };
                const own = row.kind === 'forward';
                const targets = targetsField('Hedef adresler', row.goto.filter((target) => !own || target !== row.address), addresses);
                const active = switchRow('Yönlendirme açık', row.active);
                const keep = switchRow('Kopyası kutuda kalsın', row.goto.includes(row.address));
                return {
                    title: row.address, subtitle: forwardKind(row),
                    content: [form([group(active.node, own ? keep.node : null), h('div', { class: 'mp-gap' }), targets.node], 'Kaydet', async () => {
                        const goto = targets.read().filter((value) => !own || value !== row.address).concat(own && keep.control.checked ? [row.address] : []);
                        await call('aliasUpdate', { id: row.id }, { goto, active: active.control.checked });
                        await forwardsChanged();
                        sheet.close();
                        toast('Kaydedildi');
                    }).node, canRemove ? [h('div', { class: 'mp-gap' }), group(navRow('Yönlendirmeyi sil', () => sheet.push(aliasDeleteView(row.id, row.address)), { tone: 'danger' }))] : null],
                };
            };
        }

        const aliasDeleteView = (id, address) => confirmView({
            title: 'Yönlendirmeyi sil', subtitle: address, text: 'Bu adrese gelen e-postalar artık hedefe iletilmez.', label: 'Sil', busy: 'Siliniyor…',
            run: async (sheet) => { await call('aliasDelete', { id }); await forwardsChanged(); sheet.close(); toast('Yönlendirme silindi'); },
        });

        function catchAllView(row, mailboxes) {
            return (sheet) => {
                const state = row.catch_all;
                const known = mailboxes.includes(state.target);
                const items = mailboxes.map((value) => [value, value]);
                if (state.target && !known) items.unshift([state.target, state.target]);
                const enabled = switchRow('Seçtiğim kutuya düşsün', state.active, 'Kapalıyken bu e-postalar geri çevrilir.', { disabled: items.length === 0 });
                const target = select(items, state.target || (mailboxes.includes('info@' + row.domain) ? 'info@' + row.domain : mailboxes[0]));
                return {
                    title: '@' + row.domain, subtitle: 'Karşılığı olmayan adresler',
                    content: [form([group(enabled.node), h('div', { class: 'mp-gap' }), items.length ? field('Hedef kutu', target, state.external ? 'Şu anki hedef bir dış adres. Değiştirirseniz yalnız kendi kutularınızdan birini seçebilirsiniz.' : null) : note('Önce bir posta kutusu açın.')], 'Kaydet', async () => {
                        await call('catchAllSave', {}, { domain: row.domain, target: target.value && target.value !== state.target ? target.value : (state.external ? null : target.value || null), enabled: enabled.control.checked });
                        await forwardsChanged();
                        sheet.close();
                        toast('Kaydedildi');
                    }).node, canRemove && state.id ? [h('div', { class: 'mp-gap' }), group(navRow('Yönlendirmeyi sil', () => sheet.push(aliasDeleteView(state.id, '@' + row.domain)), { tone: 'danger' }))] : null],
                };
            };
        }

        const COPY_CONSENT = 'Bu kutuyu kullanan kişiyi, gönderdiği e-postaların kopyalandığı konusunda bilgilendirdim.';
        const consentMissing = (box) => invalid('Kutuyu kullanan kişiyi bilgilendirdiğinizi onaylayın.', box);

        function copyCreateView(mailboxes) {
            return (sheet) => {
                const items = mailboxes.map((value) => [value, value]);
                const from = select(items, mailboxes[1]);
                const to = select(items, mailboxes[0]);
                const ack = consent(COPY_CONSENT);
                return {
                    title: 'Giden kopya ekle',
                    content: form([field('Gönderen kutu', from), field('Kopyanın gideceği kutu', to), ack.node], 'Ekle', async () => {
                        if (from.value === to.value) throw invalid('Kopya aynı kutuya gönderilemez.', to);
                        if (!ack.box.checked) throw consentMissing(ack.box);
                        await call('copyCreate', {}, { mailbox: from.value, target: to.value });
                        await refresh('collector');
                        sheet.close();
                        toast('Giden kopya eklendi');
                    }, { busy: 'Ekleniyor…' }).node,
                };
            };
        }

        function copyView(copy, mailboxes) {
            return (sheet) => {
                const active = switchRow('Kopya gönderilsin', copy.active);
                const items = mailboxes.filter((value) => value !== copy.mailbox).map((value) => [value, value]);
                if (!mailboxes.includes(copy.target)) items.unshift([copy.target, copy.target]);
                const to = select(items, copy.target);
                const ack = consent(COPY_CONSENT);
                ack.node.hidden = true;
                active.control.addEventListener('change', () => { ack.node.hidden = copy.active || !active.control.checked; });
                return {
                    title: 'Giden kopya', subtitle: copy.mailbox,
                    content: [form([group(active.node), h('div', { class: 'mp-gap' }), field('Kopyanın gideceği kutu', to), ack.node], 'Kaydet', async () => {
                        if (!ack.node.hidden && !ack.box.checked) throw consentMissing(ack.box);
                        const change = { active: active.control.checked };
                        if (to.value !== copy.target) change.target = to.value;
                        await call('copyUpdate', { id: copy.id }, change);
                        await refresh('collector');
                        sheet.close();
                        toast('Kaydedildi');
                    }).node, canRemove ? [h('div', { class: 'mp-gap' }), group(navRow('Kopyayı sil', () => sheet.push(confirmView({
                        title: 'Kopyayı sil', subtitle: copy.mailbox, text: 'Bu kutudan gönderilen e-postaların kopyası artık ' + copy.target + ' adresine gitmez.', label: 'Sil', busy: 'Siliniyor…',
                        run: async (inner) => { await call('copyDelete', { id: copy.id }); await refresh('collector'); inner.close(); toast('Kopya silindi'); },
                    })), { tone: 'danger' }))] : null],
                };
            };
        }

        // ── Güvenlik ────────────────────────────────────────────────────

        const CHECKS = [
            ['spf', 'Gönderen doğrulama (SPF)', 'Adınıza hangi sunucuların e-posta gönderebileceğini bildirir.'],
            ['dkim', 'İmza (DKIM)', 'Gönderdiğiniz e-postalar imzalanır; yolda değişmediği anlaşılır.'],
            ['dmarc', 'Sahte e-posta kuralı (DMARC)', 'Adınıza gönderilen sahte e-postalara ne olacağını belirler.'],
            ['mta_sts', 'Şifreli teslim (MTA-STS)', 'Size gelen e-postaların şifreli bağlantıyla teslim edilmesini ister.'],
            ['tls_rpt', 'Teslim raporu (TLS)', 'Şifreli teslimde sorun olursa diğer sunucular bildirir.'],
        ];
        const POLICIES = [
            ['none', 'İzle', 'Hiçbir e-posta engellenmez, yalnız rapor toplanır. Başlangıç için önerilir.'],
            ['quarantine', 'Spam’e at', 'Doğrulanamayan e-postalar alıcının spam klasörüne düşer.'],
            ['reject', 'Reddet', 'Doğrulanamayan e-postalar hiç teslim edilmez.'],
        ];
        const broken = (check) => !check || check.status === 'missing' || check.status === 'different';
        const checkText = (check) => (!check || check.status === 'missing' ? ['Eksik', 'danger'] : check.status === 'different' ? ['Farklı', 'warn'] : check.status === 'ok' ? ['Tamam', 'ok'] : ['Geçişten sonra', null]);

        function drawSecurity(security) {
            const domains = security.domains;
            const missing = domains.reduce((sum, row) => sum + CHECKS.filter(([key]) => broken(row.checks[key])).length, 0);
            const summary = domains.length === 0 ? 'Henüz e-posta için açılmış alan adı yok.' : missing === 0 ? (domains.length > 1 ? 'Alan adlarınız korunuyor.' : 'Alan adınız korunuyor.') : missing + ' ayar eksik ya da farklı.';
            return [
                pageHead(summary),
                domains.map((row) => {
                    const faults = CHECKS.filter(([key]) => broken(row.checks[key]));
                    const rows = CHECKS.map(([key, title, help]) => {
                        const [value, tone] = checkText(row.checks[key]);
                        const policy = POLICIES.find(([name]) => name === row.dmarc_policy);
                        if (key === 'dmarc' && row.mode === 'local' && row.dns_managed && has.manage && policy) {
                            return navRow(title, () => openSheet(dmarcView(row)), { key: 'dmarc:' + row.domain, hint: help, value: broken(row.checks.dmarc) ? value : policy[1] });
                        }
                        return factRow(title, value, { tone, hint: help });
                    });
                    const rate = row.rate_limit || {};
                    const per = { s: 'saniyede', m: 'dakikada', h: 'saatte', d: 'günde' }[rate.frame] || 'saatte';
                    return h('section', { class: 'mp-section', 'aria-label': row.domain },
                        h('h3', { class: 'mp-section-title' }, row.domain),
                        faults.length ? h('div', { class: 'mp-banner mp-banner--warn' }, h('p', {}, faults.length + ' DNS kaydı düzeltilmeli.'), has.domains ? link('Kayıtları gör', () => openSheet(domainView(row.domain, false))) : null) : null,
                        row.mode !== 'local' ? note('Gelen e-postalar henüz başka sağlayıcıda. Bazı ayarlar geçişten sonra açılır.') : null,
                        group(factRow('Virüs taraması', security.antivirus === false ? 'Kapalı' : 'Açık', { tone: security.antivirus === false ? 'danger' : 'ok', hint: 'Virüslü e-posta teslim edilmez.' }), rows,
                            factRow('Gönderim sınırı', rate.value ? per + ' ' + number(rate.value) + ' e-posta' : 'Paket sınırı', { hint: 'Bir hesap ele geçirilse bile toplu spam gönderilmesini önler.' })));
                }),
                h('h3', { class: 'mp-section-title' }, 'Karantina'),
                loaded(() => read('quarantine'), (data) => quarantineList(data.items), 2),
            ];
        }

        function quarantineList(items) {
            if (items.length === 0) return empty('Bekleyen e-posta yok', 'Spam ya da virüs şüphesiyle durdurulan e-postalar burada görünür.');
            const slot = h('div', {});
            const draw = () => {
                slot.replaceChildren(group(items.slice(0, quarantineShown).map((item) => navRow(item.subject || '(konu yok)', () => openSheet(quarantineView(item)), {
                    key: 'q:' + item.id, hint: (item.sender || '(gönderen yok)') + ' → ' + item.mailbox, value: item.virus ? 'Virüs' : dateText(item.created_at), tone: item.virus ? 'virus' : null,
                }))), note('Güvendiğiniz bir e-postayı açıp alıcısına teslim edebilirsiniz.'));
                if (items.length > quarantineShown) append(slot, button('Daha fazla göster', () => { quarantineShown += 20; draw(); }));
            };
            draw();
            return slot;
        }

        function quarantineView(item) {
            const done = async (sheet, text) => { await refresh('quarantine'); sheet.close(); toast(text); };
            return (sheet) => {
                const alert = alertBox();
                const release = async () => { await call('quarantineRelease', { id: item.id }); await done(sheet, 'E-posta teslim edildi'); };
                return {
                    title: item.subject || '(konu yok)',
                    content: [
                        group(factRow('Gönderen', item.sender || '(gönderen yok)'), factRow('Alıcı', item.mailbox), factRow('Tarih', dateText(item.created_at, true)), factRow('Neden', item.virus ? 'Virüs bulundu' : 'Spam şüphesi (puan ' + number(item.score, 1) + ')', { tone: item.virus ? 'danger' : null })),
                        alert,
                        has.manage ? button('Alıcıya teslim et', (event) => {
                            if (!item.virus) { act(event.currentTarget, alert, release); return; }
                            sheet.push(confirmView({ title: 'Virüslü e-postayı teslim et', text: 'Bu e-postada virüs bulundu. Yine de ' + item.mailbox + ' adresine teslim edilsin mi?', label: 'Yine de teslim et', run: release }));
                        }, 'main') : null,
                        canRemove ? [h('div', { class: 'mp-gap' }), group(navRow('Kalıcı olarak sil', () => sheet.push(confirmView({
                            title: 'E-postayı sil', text: 'Bu e-posta kalıcı olarak silinir ve alıcısına ulaşmaz.', label: 'Sil', busy: 'Siliniyor…',
                            run: async (inner) => { await call('quarantineDelete', { id: item.id }); await done(inner, 'E-posta silindi'); },
                        })), { tone: 'danger' }))] : null,
                    ],
                };
            };
        }

        function dmarcView(row) {
            const save = async (sheet, policy) => {
                await call('dmarcSave', { domain: row.domain }, { policy });
                await refresh('security');
                sheet.close();
                toast('Kaydedildi');
            };
            return (sheet) => {
                const policy = choices('Doğrulanamayan e-postalar', POLICIES, row.dmarc_policy);
                return {
                    title: 'Sahte e-posta kuralı', subtitle: row.domain,
                    content: form([policy.node, note('Başkasının sizin adınıza gönderdiği e-postalar için geçerlidir.')], 'Kaydet', async () => {
                        const value = policy.value;
                        if (value !== 'reject' || row.dmarc_policy === 'reject') { await save(sheet, value); return; }
                        sheet.push(confirmView({
                            title: 'Reddet seçilsin mi?', subtitle: row.domain, danger: false, label: 'Reddet’i seç', busy: 'Kaydediliyor…',
                            text: 'Doğrulanamayan e-postalar hiç teslim edilmez. Adınıza e-posta gönderen başka bir hizmet (bülten, fatura, form) varsa önce SPF kaydına eklendiğinden emin olun.',
                            run: (inner) => save(inner, 'reject'),
                        }));
                    }).node,
                };
            };
        }

        // ── Alan adları ─────────────────────────────────────────────────

        const domainStatus = (row) => (row.status === 'failed' ? 'Hata' : row.mx_active ? 'Çalışıyor' : row.status === 'pending' ? 'DNS bekliyor' : 'Başka sağlayıcıda');

        function drawDomains(overview) {
            const limit = overview.package.domain_limit;
            const full = limit !== null && overview.usage.domains >= limit;
            const reasonId = uid('why');
            const add = has.manage && overview.available_domains.length ? button('Alan adı ekle', () => openSheet(domainAddView(overview.available_domains)), 'primary', { disabled: full, 'aria-describedby': full ? reasonId : null, 'data-key': 'add' }) : null;
            return [
                pageHead(limit === null ? 'E-posta için bağlı alan adları' : number(overview.usage.domains) + ' / ' + number(limit) + ' alan adı', add,
                    add && full ? h('p', { class: 'mp-reason', id: reasonId }, 'Paketinizdeki alan adı sınırı doldu. ', pageAllowed('paket') ? link('Paketi yükselt', () => go('paket')) : null) : null),
                overview.domains.length ? group(overview.domains.map((row) => (row.shared
                    ? factRow(row.domain, domainStatus(row), { hint: 'Ortak alan adı' + (row.owner_site ? ': ' + row.owner_site + ' yönetir' : '') })
                    : navRow(row.domain, () => openSheet(domainView(row.domain, !row.is_primary)), { key: 'domain:' + row.domain, value: domainStatus(row), hint: [row.is_primary ? 'Ana alan adı' : null, row.dns_managed ? 'DNS kayıtlarını biz yönetiyoruz' : 'DNS kayıtları elle eklenir'].filter(Boolean).join(' · ') }))))
                    : empty('Henüz bağlı alan adı yok'),
                overview.available_domains.length === 0 ? note('Başka bir alan adıyla e-posta kullanmak için bizimle iletişime geçin.') : null,
            ];
        }

        function domainAddView(available) {
            return (sheet) => {
                const domain = select(available.map((name) => [name, name]), available[0]);
                return {
                    title: 'Alan adı ekle',
                    content: form([field('Alan adı', domain), note('Eklemek gelen e-postaları değiştirmez. Geçişi DNS kayıtları ekranından siz başlatırsınız.')], 'Ekle', async () => {
                        const name = domain.value;
                        await call('domainAdd', {}, { domain: name });
                        forget('security', 'collector');
                        await refresh('overview');
                        sheet.replace(domainView(name, true));
                        toast(name + ' eklendi');
                    }, { busy: 'Ekleniyor…' }).node,
                };
            };
        }

        function domainView(domain, removable) {
            return (sheet) => {
                const alert = alertBox();
                const slot = h('div', {});
                const changed = () => { forget('security'); refresh('overview'); };
                const draw = (state) => {
                    const faults = state.records.filter((record) => record.status !== 'ok');
                    const right = state.records.filter((record) => record.status === 'ok');
                    const managed = state.dns_managed && has.manage;
                    slot.replaceChildren();
                    append(slot, [
                        h('p', { class: 'mp-text' }, state.mx_active ? 'Gelen e-postalar bu kutulara düşüyor. ' : 'Gelen e-postalar henüz bu kutulara düşmüyor. ', faults.length ? faults.length + ' kayıt eksik ya da farklı.' : 'Bütün kayıtlar doğru.'),
                        alert,
                        managed && faults.length ? button('Eksik kayıtları ekle', (event) => act(event.currentTarget, alert, async () => { draw(await call('dnsApply', { domain })); changed(); toast('Kayıtlar yazıldı'); }), state.mx_active ? 'main' : null) : null,
                        managed && !state.mx_active ? button('Gelen e-postaları buraya al', () => sheet.push(confirmView({
                            title: 'Gelen e-postaları buraya al', subtitle: domain, danger: false, label: 'Geçişi başlat', busy: 'Geçiliyor…',
                            text: ['Bu alan adına gelen bütün e-postalar artık bu kutulara düşer. Eski sağlayıcıdaki kutulara yeni e-posta gelmez.', 'Önce kutuların açıldığından ve eski e-postaların en az bir kez taşındığından emin olun.'],
                            run: async (inner) => { await call('domainActivate', { domain }); changed(); inner.back(); toast('Geçiş başladı; birkaç saat sürebilir'); },
                        })), 'main') : null,
                        !state.dns_managed && faults.length ? note('Aşağıdaki kayıtları alan adınızın DNS panelinde ekleyin. Yayılması birkaç saat sürebilir.') : null,
                        faults.length ? [caption('Düzeltilecek kayıtlar'), faults.map(recordCard)] : null,
                        right.length ? h('details', { class: 'mp-details' }, h('summary', {}, 'Doğru kayıtlar (' + right.length + ')'), right.map(recordCard)) : null,
                        canRemove && removable ? [h('div', { class: 'mp-gap' }), group(navRow('Alan adını kaldır', () => sheet.push(confirmView({
                            title: 'Alan adını kaldır', subtitle: domain, text: 'Bu alan adı e-postadan kaldırılır. Kutusu varsa önce kutular silinmelidir.', word: domain, label: 'Kaldır', busy: 'Kaldırılıyor…',
                            run: async (inner) => { await call('domainRemove', { domain }); forget('security', 'collector', 'aliases', 'mailboxes'); await refresh('overview'); inner.close(); toast(domain + ' kaldırıldı'); },
                        })), { tone: 'danger' }))] : null,
                    ]);
                };
                const load = loaded(() => call('dns', { domain }), (state) => { draw(state); return slot; }, 4);
                return { title: domain, subtitle: 'DNS kayıtları', content: [load, h('p', { class: 'mp-links' }, link('Yeniden kontrol et', () => sheet.redraw()))] };
            };
        }

        function recordCard(record) {
            const line = (label, value, copy) => h('div', { class: 'mp-record-line' }, h('dt', {}, label), h('dd', {}, h('code', {}, value), copy ? copyButton(value, copy) : null));
            const [status, tone] = checkText(record);
            return h('dl', { class: 'mp-group mp-record' },
                h('div', { class: 'mp-record-head' }, h('strong', {}, record.type), h('span', { class: 'is-' + tone }, status)),
                line('Ad', record.name, 'Kayıt adını'), line('Değer', record.value, 'Kayıt değerini'), record.priority !== undefined ? line('Öncelik', String(record.priority)) : null,
                record.status === 'different' && record.current ? line('Şu an', record.current) : null);
        }

        // ── Taşıma ──────────────────────────────────────────────────────

        const moveState = (row) => (row.running ? ['running', 'Kopyalanıyor'] : row.success === true ? ['success', 'Başarılı'] : row.success === false ? ['error', 'Hata'] : ['queued', 'Sırada']);

        function drawMigrations(data, mailboxData) {
            const addresses = mailboxData.mailboxes.map((row) => row.address);
            const all = data.migrations;
            const list = h('div', { class: 'mp-list' });
            const drawList = () => {
                const needle = fold(moves.q.trim());
                const shown = all.filter((row) => (needle === '' || fold([row.mailbox, row.user, row.host].join(' ')).includes(needle)) && (moves.status === '' || moveState(row)[0] === moves.status) && (moves.active === '' || row.active === (moves.active === 'active')));
                list.replaceChildren(shown.length ? group(shown.map((row) => navRow(row.mailbox, () => openSheet(migrationView(row)), { key: 'move:' + row.id, hint: row.user + ', ' + row.host, value: row.active ? moveState(row)[1] : 'Durduruldu' })))
                    : all.length ? empty('Sonuç bulunamadı', null, button('Süzgeçleri temizle', () => { Object.assign(moves, { q: '', status: '', active: '' }); render(true); }))
                        : empty('Süren taşıma yok', 'Eski sağlayıcınızdaki e-postaları buradaki kutulara kopyalayabilirsiniz. Eski kutunuzdan bir şey silinmez.'));
            };
            const tools = h('div', {});
            const refreshTools = () => tools.replaceChildren(toolbar({
                placeholder: 'Kutu ya da eski adres ara', value: moves.q, onsearch: (value) => { moves.q = value; drawList(); },
                buttons: [filterButton('Süz', moves.status !== '' || moves.active !== '', () => openSheet((sheet) => {
                    const pick = (key, label, items) => field(label, select(items, moves[key], { onchange: (event) => { moves[key] = event.target.value; refreshTools(); drawList(); } }));
                    return { title: 'Süz', content: [pick('status', 'Durum', [['', 'Tümü'], ['running', 'Kopyalanıyor'], ['success', 'Başarılı'], ['error', 'Hata'], ['queued', 'Sırada']]), pick('active', 'Çalışma', [['', 'Tümü'], ['active', 'Açık'], ['stopped', 'Durduruldu']]), button('Tamam', sheet.close, 'main')] };
                })), iconButton('refresh', 'Yenile', () => refresh('migrations'), { 'data-key': 'reload' })],
            }));
            if (all.length >= TOOLS_FROM) refreshTools();
            drawList();
            const add = has.manage ? button('Taşıma başlat', () => openSheet(migrationCreateView(addresses)), 'primary', { disabled: addresses.length === 0, 'data-key': 'add' }) : null;
            return [
                pageHead(all.length ? 'Kopyalama 20 dakikada bir tekrarlanır' : 'Eski e-postalarınızı buraya getirin', add, add && addresses.length === 0 ? h('p', { class: 'mp-reason' }, 'Önce bir posta kutusu açın. ', link('Kutular', () => go('kutular'))) : null),
                tools, list,
                all.length && all.length < TOOLS_FROM ? h('p', { class: 'mp-links' }, link('Durumu yenile', () => refresh('migrations'), { 'data-key': 'reload' })) : null,
                has.manage ? hpostaSection() : null, guide(),
            ];
        }

        /** Shown only when the API offers Hostinger mailboxes for this customer. */
        function hpostaSection() {
            const slot = h('div', {});
            read('hposta').then((data) => {
                if (!data.available || data.mailboxes.length === 0) return;
                const checks = data.mailboxes.map((row) => {
                    const box = h('input', { type: 'checkbox', class: 'mp-check', id: uid('h'), value: row.id, disabled: row.migration_id !== null });
                    return [box, h('label', { class: 'mp-row mp-row--choice', for: box.id }, h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, row.email), h('span', { class: 'mp-row-hint' }, row.migration_id !== null ? 'Taşınıyor' : row.in_comail ? 'Kutusu açık' : 'Kutu kendiliğinden açılır')), box)];
                });
                const start = button('Seçilenleri taşı', () => {
                    const ids = checks.map(([box]) => box).filter((box) => box.checked).map((box) => box.value);
                    openSheet(confirmView({
                        title: 'Hostinger’dan taşı', subtitle: ids.length + ' kutu', danger: false, label: 'Taşımayı başlat', busy: 'Başlatılıyor…',
                        text: ['Seçilen kutuların Hostinger’daki şifresi değişir ve buradaki kutu aynı şifreyle açılır.', 'Yeni şifreler bir kez gösterilir. Telefon ve bilgisayarlarda da güncellenmesi gerekir.'],
                        run: async (sheet) => {
                            const results = (await call('hpostaStart', {}, { mailbox_ids: ids })).results;
                            forget('hposta');
                            await refresh('migrations', 'mailboxes', 'overview');
                            sheet.replace(secretsView('Taşıma başladı', ['Bu şifreler hem Hostinger’da hem burada geçerlidir.'],
                                results.filter((row) => row.password || !row.ok).map((row) => ({ address: row.email, password: row.password || null, message: row.message || 'Taşınamadı.' }))));
                        },
                    }));
                }, null, { disabled: true });
                checks.forEach(([box]) => box.addEventListener('change', () => { start.disabled = !checks.some(([item]) => item.checked); }));
                append(slot, [h('h3', { class: 'mp-section-title' }, 'Hostinger kutularınız'), group(checks.map(([, row]) => row)), h('div', { class: 'mp-gap' }), start]);
            }).catch((error) => append(slot, [h('h3', { class: 'mp-section-title' }, 'Hostinger kutularınız'), note(error.message)]));
            return slot;
        }

        const guide = () => h('details', { class: 'mp-details mp-guide' }, h('summary', {}, 'Adım adım geçiş'), h('ol', {}, [
            'Eski sağlayıcınızdaki adreslerin aynısını Kutular sayfasında açın.', 'Her kutu için “Taşıma başlat” ile eski hesabın bilgilerini girin.',
            'İlk kopyalamanın “Başarılı” olmasını bekleyin. Büyük kutularda saatler sürebilir; bu sırada eski adrese gelenler de kopyalanır.',
            'Alan adları sayfasında “Gelen e-postaları buraya al” düğmesine basın. DNS kayıtlarını siz yönetiyorsanız oradaki kayıtları alan adı panelinize girin.',
            'Telefon ve bilgisayarlardaki hesapları yeniden kurun.', 'Birkaç gün sonra taşımaları silin. Kopyalanan e-postalar kutuda kalır.',
        ].map((text) => h('li', {}, text))));

        function migrationView(row) {
            return (sheet) => ({
                title: row.mailbox, subtitle: 'Taşıma',
                content: [
                    group(factRow('Durum', moveState(row)[1] + (row.active ? '' : ' (durduruldu)'), { tone: row.success === false ? 'danger' : null }), factRow('Eski hesap', row.user), factRow('Sunucu', row.host + ':' + row.port), factRow('Güvenlik', secureText(row.security)), factRow('Son çalışma', dateText(row.last_run_at, true) || 'Henüz yok')),
                    row.success === false ? note((row.exit_status ? 'Sunucunun yanıtı: ' + row.exit_status + '. ' : '') + 'Eski hesabın adresini, şifresini ve IMAP izninin açık olduğunu kontrol edin; sonra bu taşımayı silip yeniden başlatın.') : null,
                    canRemove ? [h('div', { class: 'mp-gap' }), group(navRow('Taşımayı sil', () => sheet.push(confirmView({
                        title: 'Taşımayı sil', subtitle: row.mailbox, text: 'Kopyalanan e-postalar kutuda kalır; yeni kopyalama yapılmaz.', label: 'Sil', busy: 'Siliniyor…',
                        run: async (inner) => { await call('migrationDelete', { id: row.id }); forget('hposta'); await refresh('migrations'); inner.close(); toast('Taşıma silindi'); },
                    })), { tone: 'danger' }))] : null,
                ],
            });
        }

        function migrationCreateView(addresses) {
            return (sheet) => {
                const preset = select(PRESETS.map(([key, label]) => [key, label]), 'gmail');
                const help = note('');
                help.classList.add('mp-note--lead');
                const mailbox = select(addresses.map((value) => [value, value]), addresses[0]);
                const host = plainInput({ maxlength: 253, placeholder: 'imap.ornek.com' });
                const port = input({ type: 'number', min: 1, max: 65535, inputmode: 'numeric' });
                const security = select([['SSL', 'SSL/TLS'], ['TLS', 'STARTTLS'], ['PLAIN', 'Yok (önerilmez)']], 'SSL');
                const custom = h('div', {}, field('IMAP sunucusu', host), h('div', { class: 'mp-pair' }, field('Port', port), field('Güvenlik', security)));
                const user = plainInput({ maxlength: 255, inputmode: 'email', placeholder: 'ad@ornek.com' });
                const password = plainInput({ type: 'password', maxlength: 255, autocomplete: 'off' });
                const apply = () => {
                    const row = PRESETS.find(([key]) => key === preset.value);
                    [, , host.value, port.value, security.value, help.textContent] = row;
                    custom.hidden = preset.value !== 'custom';
                };
                preset.addEventListener('change', apply);
                apply();
                return {
                    title: 'Taşıma başlat',
                    content: form([field('Eski sağlayıcı', preset), help, custom, field('Eski hesabın adresi', user), field('Eski hesabın şifresi', password, 'Yalnız kopyalama için kullanılır.'), field('E-postalar bu kutuya kopyalansın', mailbox)], 'Taşımayı başlat', async () => {
                        const name = need('IMAP sunucusu', host).toLowerCase();
                        const login = need('Eski hesabın adresi', user);
                        if (password.value === '') throw invalid('Eski hesabın şifresi zorunlu.', password);
                        await call('migrationCreate', {}, { mailbox: mailbox.value, host: name, port: Number(port.value), user: login, password: password.value, security: security.value });
                        await refresh('migrations');
                        sheet.close();
                        toast('Taşıma başladı');
                    }, { busy: 'Başlatılıyor…' }).node,
                };
            };
        }

        // ── Paket ───────────────────────────────────────────────────────

        const packagePrice = (pack, period) => (period === 'yearly' ? pack.price_yearly : pack.price_monthly);

        function drawBilling(data) {
            const current = data.current;
            const pack = current.package;
            const usage = current.usage;
            const periods = ['monthly', 'yearly'].filter((period) => data.packages.some((row) => packagePrice(row, period) !== null));
            if (!periods.includes(billingPeriod)) billingPeriod = periods.includes(current.period) ? current.period : periods[0] || 'monthly';
            const line = (label, used, limit, text) => h('div', { class: 'mp-use' }, h('div', { class: 'mp-use-head' }, h('span', {}, label), h('strong', {}, text)), usage ? meter(limit ? (used / limit) * 100 : 0, label) : null);
            const of = (used, limit, format) => (usage ? format(used) + ' / ' : '') + format(limit);
            const ended = ['grace', 'expired'].includes(current.status);
            const when = current.period_end ? periodText(current.period) + ', ' + dateText(current.period_end) + (ended ? ' tarihinde bitti' : ' tarihine kadar') : 'Süre sınırı yok';
            const packages = h('div', {});
            const drawPackages = () => {
                const vat = data.vat_included ? 'KDV dahil' : 'KDV hariç';
                packages.replaceChildren();
                append(packages, [
                    periods.length > 1 ? h('div', { class: 'mp-segment', role: 'group', 'aria-label': 'Ödeme dönemi' }, periods.map((period) => h('button', { type: 'button', 'aria-pressed': String(period === billingPeriod), 'data-key': 'period:' + period, onclick: () => { billingPeriod = period; drawPackages(); const on = packages.querySelector('[aria-pressed="true"]'); if (on) on.focus(); } }, periodText(period)))) : null,
                    data.packages.length ? group(data.packages.map((row) => {
                        const price = packagePrice(row, billingPeriod);
                        const buyable = has.manage && price !== null && data.methods.length > 0;
                        const text = h('span', { class: 'mp-row-main' }, h('span', { class: 'mp-row-title' }, row.name + (row.is_current ? ' (kullandığınız paket)' : '')),
                            h('span', { class: 'mp-row-hint' }, [number(row.mailbox_limit) + ' kutu', sizeMb(row.storage_mb) + ' alan', 'kutu başına en fazla ' + sizeMb(row.mailbox_max_quota_mb), number(row.alias_limit) + ' yönlendirme', row.domain_limit === null ? null : number(row.domain_limit) + ' alan adı'].filter(Boolean).join(', ')),
                            row.description ? h('span', { class: 'mp-row-hint' }, row.description) : null);
                        const cost = h('span', { class: 'mp-row-value' }, price === null ? 'Buradan satın alınamaz' : [h('strong', {}, money(price, row.currency)), h('small', {}, (billingPeriod === 'yearly' ? 'yıllık' : 'aylık') + ', ' + vat)]);
                        return buyable ? h('button', { type: 'button', class: 'mp-row', 'data-key': 'pack:' + row.slug, 'aria-haspopup': 'dialog', onclick: () => openSheet(checkoutView(data, row, billingPeriod)) }, text, cost, icon('chevron', 14)) : h('div', { class: 'mp-row mp-row--fact' }, text, cost);
                    })) : empty('Şu an satışta paket yok'),
                    note(data.methods.length ? 'Paket değişikliği ödeme alındığında başlar.' : 'Çevrimiçi ödeme şu an kapalı. Paket değişikliği için bizimle iletişime geçin.'),
                ]);
            };
            drawPackages();
            const waiting = data.orders.filter((order) => ['awaiting_transfer', 'transfer_reported'].includes(order.status));
            const returned = returnedOrder && data.orders.find((order) => order.id === returnedOrder);
            returnedOrder = null;
            return [
                pageHead(pack.name + '. ' + when),
                returned ? h('div', { class: 'mp-banner mp-banner--' + (returned.status === 'paid' ? 'info' : 'warn'), role: 'status' }, h('p', {}, returned.status === 'paid' ? 'Ödemeniz alındı; paketiniz etkin.' : 'Ödeme tamamlanmadı (' + orderText(returned.status).toLocaleLowerCase('tr') + '). Yeniden deneyebilirsiniz.')) : null,
                current.status === 'expired' ? h('div', { class: 'mp-banner mp-banner--danger' }, h('p', {}, 'Paketinizin süresi doldu. Kutular ve e-postalar silinmez; yeni kutu açmak için paketi yenileyin.')) : null,
                current.status === 'grace' ? h('div', { class: 'mp-banner mp-banner--warn' }, h('p', {}, 'Ek süredesiniz' + (current.grace_ends_at ? '; ' + dateText(current.grace_ends_at) + ' tarihine kadar yenileyin.' : '.'))) : null,
                current.over_limit ? h('div', { class: 'mp-banner mp-banner--warn' }, h('p', {}, 'Kullanımınız paket sınırlarını aşıyor. Kutular çalışır; yeni kutu ya da yönlendirme eklenemez.')) : null,
                waiting.map((order) => group(navRow(order.status === 'transfer_reported' ? 'Havaleniz kontrol ediliyor' : 'Havale bekleniyor', () => openSheet(transferView(order, data.bank)), { key: 'pay:' + order.id, hint: (order.package_name || '') + ', ' + periodText(order.period), value: money(order.amount, order.currency) }))),
                h('div', { class: 'mp-group mp-uses' },
                    line('Posta kutusu', usage && usage.mailboxes, pack.mailbox_limit, of(usage && usage.mailboxes, pack.mailbox_limit, number)),
                    line('Kutulara ayrılan alan', usage && usage.storage_allocated_mb, pack.storage_mb, of(usage && usage.storage_allocated_mb, pack.storage_mb, sizeMb)),
                    usage ? line('Dolu alan', usage.storage_used_bytes / MB, pack.storage_mb, (usage.storage_used_bytes ? sizeBytes(usage.storage_used_bytes) : '0 MB') + ' / ' + sizeMb(pack.storage_mb)) : null,
                    line('Yönlendirme', usage && usage.aliases, pack.alias_limit, of(usage && usage.aliases, pack.alias_limit, number))),
                usage ? null : note('Kullanım bilgisi şu an alınamıyor.'),
                h('h3', { class: 'mp-section-title' }, 'Paketler'), packages,
                data.orders.length ? [h('h3', { class: 'mp-section-title' }, 'Siparişler'), group(data.orders.map((order) => navRow(order.package_name || order.reference, () => openSheet(orderView(order, data.bank)), { key: 'order:' + order.id, hint: dateText(order.paid_at || order.created_at) + ', ' + orderText(order.status).toLocaleLowerCase('tr'), value: money(order.amount, order.currency) })))] : null,
            ];
        }

        function checkoutView(data, pack, period) {
            return (sheet) => {
                const account = (opts.header && opts.header.account) || {};
                const text = (label, attrs, hint) => { const control = input(attrs); return { control, node: field(label, control, hint) }; };
                const name = text('Ad soyad ya da firma', { maxlength: 160, autocomplete: 'organization' });
                const tax = text('TC kimlik / vergi no', { maxlength: 11, inputmode: 'numeric', autocomplete: 'off' });
                const office = text('Vergi dairesi', { maxlength: 120, autocomplete: 'off' }, 'Firmalar için.');
                const address = h('textarea', { class: 'mp-input', rows: 2, maxlength: 500, autocomplete: 'street-address' });
                const city = text('İl', { maxlength: 80, autocomplete: 'address-level1' });
                const district = text('İlçe', { maxlength: 80, autocomplete: 'address-level2' });
                const phone = text('Telefon', { type: 'tel', maxlength: 32, autocomplete: 'tel' });
                const email = text('E-posta', { type: 'email', maxlength: 190, autocomplete: 'email', value: account.email || '' }, 'Fatura ve ödeme bildirimleri bu adrese gelir.');
                const cards = data.methods.filter((method) => method !== 'eft').length;
                const method = choices('Ödeme yöntemi', data.methods.map((key) => (key === 'eft' ? ['eft', 'Havale / EFT', 'Banka bilgileri gösterilir. Ödeme hesabımıza geçince paket başlar.']
                    : [key, 'Kartla öde' + (cards > 1 ? ' (' + (key === 'paytr' ? 'PayTR' : 'iyzico') + ')' : ''), 'Güvenli ödeme sayfası açılır; kart bilginiz bize ulaşmaz.'])), data.methods[0]);
                const terms = safeUrl(data.distance_sales_url || 'about:blank');
                const accept = consent(terms ? [h('a', { class: 'mp-link', href: terms, target: '_blank', rel: 'noopener noreferrer' }, 'Ön bilgilendirme formunu ve mesafeli satış sözleşmesini'), ' okudum, kabul ediyorum.'] : 'Ön bilgilendirme formunu ve mesafeli satış sözleşmesini okudum, kabul ediyorum.');
                return {
                    title: pack.name, subtitle: money(packagePrice(pack, period), pack.currency) + ', ' + periodText(period).toLocaleLowerCase('tr') + ', ' + (data.vat_included ? 'KDV dahil' : 'KDV hariç'),
                    content: form([caption('Fatura bilgileri'), name.node, h('div', { class: 'mp-pair' }, tax.node, office.node), field('Adres', address), h('div', { class: 'mp-pair' }, city.node, district.node), phone.node, email.node, caption('Ödeme yöntemi'), method.node, accept.node], 'Devam et', async () => {
                        const number_ = tax.control.value.replace(/\s/g, '');
                        const billing = { name: need('Ad soyad ya da firma', name.control), tckn_or_vkn: number_ };
                        if (!/^\d{10,11}$/.test(number_)) throw invalid('TC kimlik numarası 11, vergi numarası 10 haneli olmalı.', tax.control);
                        Object.assign(billing, { tax_office: office.control.value.trim() || null, address: need('Adres', address), city: need('İl', city.control), district: need('İlçe', district.control), phone: need('Telefon', phone.control), email: need('E-posta', email.control) });
                        if (!EMAIL.test(billing.email)) throw invalid('Geçerli bir e-posta adresi yazın.', email.control);
                        if (!accept.box.checked) throw invalid('Devam etmek için sözleşmeyi kabul edin.', accept.box);
                        const back = urls.pages.paket ? safeUrl(urls.pages.paket) : null;
                        const made = await call('orderCreate', {}, { package: pack.slug, period, method: method.value, billing, return_url: back });
                        if (made.checkout_url) {
                            const target = safeUrl(made.checkout_url);
                            if (!target) throw new PanelError('api', 'Ödeme sayfası açılamadı.');
                            window.location.assign(target);
                            return;
                        }
                        await refresh('billing');
                        sheet.replace(transferView(made.order, made.bank));
                    }, { busy: 'Hazırlanıyor…' }).node,
                };
            };
        }

        function transferView(order, bank) {
            return (sheet) => {
                const reported = order.status === 'transfer_reported';
                const row = (label, value, copy) => (value ? factRow(label, value, copy ? { after: copyButton(value, copy) } : null) : null);
                return {
                    title: reported ? 'Havaleniz kontrol ediliyor' : 'Havale bilgileri', subtitle: (order.package_name || '') + ', ' + periodText(order.period),
                    content: [
                        bank ? group(row('Banka', bank.bank_name), row('Alıcı', bank.account_holder), row('IBAN', bank.iban, 'IBAN’ı'), row('Tutar', money(order.amount, order.currency)), row('Açıklama', order.reference, 'Açıklamayı')) : note('Banka bilgisi alınamadı. Lütfen bizimle iletişime geçin.'),
                        note((reported ? 'Ödeme hesabımıza geçince paketiniz başlar.' : 'Havale açıklamasına yukarıdaki kodu yazın.' + (order.expires_at ? ' Sipariş ' + dateText(order.expires_at) + ' tarihine kadar geçerlidir.' : '')) + (bank && bank.note ? ' ' + bank.note : '')),
                        has.manage && !reported ? [button('Havaleyi yaptım', () => sheet.push(reportView(order)), 'main'), h('div', { class: 'mp-gap' }), group(navRow('Siparişi iptal et', () => sheet.push(cancelView(order)), { tone: 'danger' }))] : null,
                    ],
                };
            };
        }

        function reportView(order) {
            return (sheet) => {
                const text = h('textarea', { class: 'mp-input', rows: 3, maxlength: 500 });
                return {
                    title: 'Havaleyi yaptım', subtitle: money(order.amount, order.currency) + ', ' + order.reference,
                    content: form([field('Not', text, 'İsteğe bağlı: gönderen adı, banka ya da tarih.'), note('Kontrol edip paketinizi başlatırız. Genellikle bir iş günü sürer.')], 'Bildir', async () => {
                        await call('orderTransferred', { id: order.id }, { note: text.value.trim() || null });
                        await refresh('billing');
                        sheet.close();
                        toast('Bildiriminiz alındı');
                    }, { busy: 'Bildiriliyor…' }).node,
                };
            };
        }

        const cancelView = (order) => confirmView({
            title: 'Siparişi iptal et', subtitle: order.reference, text: 'Havale yaptıysanız iptal etmeyin; “Havaleyi yaptım” ile bildirin.', label: 'Siparişi iptal et', busy: 'İptal ediliyor…',
            run: async (sheet) => { await call('orderCancel', { id: order.id }); await refresh('billing'); sheet.close(); toast('Sipariş iptal edildi'); },
        });

        function orderView(order, bank) {
            if (['awaiting_transfer', 'transfer_reported'].includes(order.status)) return transferView(order, bank);
            return (sheet) => ({
                title: order.package_name || 'Sipariş', subtitle: order.reference,
                content: [
                    group(factRow('Durum', orderText(order.status)), factRow('Tutar', money(order.amount, order.currency)), factRow('Dönem', periodText(order.period)), factRow('Yöntem', methodText(order.method)), factRow('Sipariş tarihi', dateText(order.created_at, true)), order.paid_at ? factRow('Ödeme tarihi', dateText(order.paid_at, true)) : null),
                    has.manage && order.status === 'pending' ? [h('div', { class: 'mp-gap' }), group(navRow('Siparişi iptal et', () => sheet.push(cancelView(order)), { tone: 'danger' }))] : null,
                ],
            });
        }

        // ── Start ───────────────────────────────────────────────────────

        root.classList.add('mail-panel');
        if (!opts.header) root.classList.add('mail-panel--embedded');
        drawNav();
        root.replaceChildren(nav, main, live);
        if (urls.pages.kutular) {
            readUrl();
            const query = new URLSearchParams(window.location.search);
            if (query.has('comail_order')) {
                returnedOrder = query.get('comail_order');
                window.history.replaceState({ mailPanel: page }, '', window.location.pathname);
            }
            listen(window, 'popstate', () => {
                const found = Object.keys(PAGES).find((key) => urls.pages[key] && new URL(urls.pages[key], window.location.href).pathname === window.location.pathname);
                if (!found) return;
                if (found === 'kutular') readUrl();
                go(found, true);
            });
        }
        // Back online: a page that failed for lack of a connection draws itself.
        listen(window, 'online', () => { if (main.querySelector('[data-error="offline"]')) render(); });
        render();

        return {
            go,
            refresh() { cache.clear(); return render(true); },
            destroy() {
                if (dialog) dialog.close();
                listeners.abort();
                drawToken += 1;
                root.replaceChildren();
            },
        };
    }

    window.MailPanel = { mount };

    const auto = () => document.querySelectorAll('[data-mail-panel]').forEach((element) => {
        const options = JSON.parse(element.getAttribute('data-mail-panel'));
        element.removeAttribute('data-mail-panel');
        mount(element, options);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto);
    else auto();
}());
