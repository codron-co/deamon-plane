# Mail-only customers: implementation plan

**Goal:** Customers who only buy corporate mail live in Plane without any Coolify resource, and manage their mail on `posta.codron.co` with exactly the features the CMS mail module has.

**Architecture:** `sites.kind` = `cms` | `mail`, with a global scope that hides mail customers from every existing `Site` query. The signed CMS mail API (`SiteComailController`, `SiteComailSecurityController`, `SiteComailBillingController`) is the single server implementation: the same endpoint list is mounted for the customer screen (manager session) and for operators, so features cannot drift. One vanilla JS panel (`mail-panel.js`) drives both screens.

**Tech stack:** Laravel, Blade, `public/css`, vanilla JS, PHPUnit. No new dependency.

**Spec:** [2026-12-23-mail-only-customers.md](2026-12-23-mail-only-customers.md)

## Global constraints

- A mail customer never causes a Coolify, Cloudflare Turnstile, database, theme or site-agent call.
- Existing behaviour for CMS sites does not change; the whole suite stays green.
- No secret, password or token in logs, audit rows, session flashes or commits. No invented price.
- Operator copy in `lang/tr` and `lang/en`; customer screen in Turkish, formal "siz".
- No page reload on lists, no `confirm()`/`alert()`, icon buttons carry `aria-label` and `title`, contrast at least 4.5:1, no eyebrow labels or decorative badges.
- Deletes and closing need `ops.danger` for operators and a typed-out in-page confirmation for customers.

## Review focus

- Manager of A requests a mailbox, alias, order or quarantine item of B: 404/403, nothing changes (Task 5).
- Reset link opened by a link preview, twice, after expiry, or after the mailbox was deleted or moved: never consumed by GET; the rest refused (Task 4).
- Existing mailcow domain that is inactive and has no mailbox: adoption leaves it inactive, keeps DKIM `cm2` and the send limit (Task 2).
- A scheduled job or fleet action that loads all sites: skips mail customers (Task 1).
- Staff panel paths on the customer host and customer paths on the staff host: 404 (Task 5).

---

### Task 1: Site kind and shared endpoint list

**Files:** migration `add_kind_to_sites_table`; create `app/Models/Scopes/CmsSitesScope.php`, `routes/comail-endpoints.php`; modify `app/Models/Site.php`, `database/factories/SiteFactory.php`, `routes/internal-site-comail.php`, the relations and mail jobs/services that must see both kinds; test `tests/Feature/MailCustomers/SiteKindTest.php`.

**Produces:**
- `sites.kind` string(16), default `cms`, indexed. `Site::KIND_CMS`, `Site::KIND_MAIL`, `isMailOnly(): bool`, `Site::withMail(): Builder` (both kinds), `Site::mailOnly(): Builder`; factory state `mailOnly()`.
- `routes/comail-endpoints.php`: every current route of `internal-site-comail.php` except `/smtp-*`, included by it unchanged. Controllers keep reading the `mailSite` request attribute.

- [ ] Tests: `Site::query()` and route binding skip a mail customer; `Site::withMail()` finds both; `SiteComailDomain`, `MailOrder`, `MailSubscription`, `OpsNotification` and the audit subject resolve it; `EnsureSiteMailSignature` refuses it; each scheduled job run with one mail customer sends no HTTP request to Coolify or an agent; `ComailSiteConfigurer::queue()` dispatches nothing for it; slug and domain validation of a new CMS site rejects one held by a mail customer; `ApplyComailPackageJob`, billing expiry, welcome mail and webmail SSO work for it.
- [ ] See them fail, implement, see them pass, run the full suite, commit.

### Task 2: Create and adopt

**Files:** create `app/Services/MailCustomers/MailCustomerCreator.php`; modify `ComailDomainProvisioner.php`; test `MailCustomerCreatorTest.php`.

**Produces:** `MailCustomerCreator::create(string $name, string $domain, MailPackage $package): Site` (status active, slug from the domain, no agent secret); `ComailDomainProvisioner::ensure(Site $site, string $domain, bool $primary, bool $adopt = false)`; `ComailDomainProvisioner::setActive(SiteComailDomain $row, bool $active): void`, refusing `true` with `domain_without_mailboxes`.

- [ ] Tests: new domain is added with package limits; existing inactive domain with `adopt` gets no `edit/domain`, no `add/dkim`, stores selector `cm2` and its key, keeps the rate limit; DNS check looks at `cm2._domainkey` and reports a leftover `dkim._domainkey` neither as correct nor as the expected record; `applyLimits` never sends `active`; mailcow failure leaves no half-created customer; domain held by any site is refused.
- [ ] Fail, implement, pass, commit.

### Task 3: Operator screens

**Files:** `routes/ops/mail-customers.php`, `app/Http/Controllers/Ops/MailCustomerController.php`, `resources/views/ops/mail-customers/{index,create,show}.blade.php`, `public/js/mail-customers.js`, nav, palette, `lang/*`, `RouteToolCatalog` entries, `docs/modules/mcp.md`; test `MailCustomerOpsTest.php`.

**Consumes:** Tasks 1, 2, 4, 5 (`MailManagers`), 6 (`mail-panel.js`).

**Produces:** `/mail-customers` (list; segments all / DNS missing / storage nearly full / closed), `/mail-customers/create`, `/mail-customers/{mailCustomer}`, and `/mail-customers/{mailCustomer}/api/*` = `comail-endpoints.php` with staff auth: reads need the mail view permission, writes the manage permission, deletes `ops.danger`. Actions: package, close/reopen, invite/revoke manager. The list reads stored values, never one mailcow call per row.

- [ ] Tests: permissions per role, package required, create + adopt, close sets mailcow inactive and reopen active, other kinds 404, list filters, MCP tools for list/create/get.
- [ ] Fail, implement, pass, commit.

### Task 4: Password reset link

**Files:** migration `create_mail_password_links_table`; `app/Models/MailPasswordLink.php`, `app/Services/MailCustomers/MailPasswordLinks.php`, `app/Http/Controllers/MailPortal/PasswordLinkController.php`, `resources/views/mail-portal/password.blade.php`; endpoint `POST /mailboxes/{address}/password-link` in `comail-endpoints.php`; test `MailPasswordLinkTest.php`.

**Produces:** `MailPasswordLinks::create(Site $site, string $address, string $actor): array{url: string, expires_at: string}`, `find(string $token): ?MailPasswordLink`, `consume(string $token, string $password): void`. 40 random characters, SHA-256 stored, 24 hours, single use claimed atomically, a new link cancels the old. Page `GET|POST /sifre/{token}`, `no-store`, `Referrer-Policy: no-referrer`, noindex. Works for CMS sites as well.

- [ ] Tests: GET does not consume; second POST, expired, replaced and deleted-mailbox links are refused with the same page; mailcow failure leaves the link usable; short password shows the API rule; forced change is cleared; audit row without password or token; foreign mailbox refused.
- [ ] Fail, implement, pass, commit.

### Task 5: Customer sign-in and host

**Files:** migration `create_mail_managers_table` (site_id, name, email unique per site, password nullable, invite_token_hash, invite_expires_at, last_login_at, favorites json, disabled_at, remember_token); `app/Models/MailManager.php`, `app/Services/MailCustomers/MailManagers.php`, `app/Http/Middleware/{RestrictMailPortalHost,ResolveMailCustomer}.php`, `app/Http/Controllers/MailPortal/{Auth,Panel}Controller.php`, `routes/mail-portal.php`, `config/auth.php` guard `mail`, `config/ops.php` `mail_portal.host` (default `posta.codron.co`), mail templates; test `MailPortalAuthTest.php`, `MailPortalApiTest.php`.

**Produces:** `MailManagers::invite(Site $site, string $email, ?string $name, string $actor): array{manager: MailManager, url: string}`, `revoke(MailManager $manager): void`. Paths `/giris`, `/cikis`, `/davet/{token}`, `/sifremi-unuttum`, `/kutular` and the other panel pages, `/api/*` = `comail-endpoints.php`. `/` goes to `/kutular`. The staff IP list does not apply; staff paths are 404 there. One e-mail may manage several customers: pick after sign-in.

- [ ] Tests: the portal endpoint list equals the CMS one (minus `/smtp-*`); isolation per endpoint; login throttle and identical answer for unknown and wrong; revoked or closed customer loses the session at the next request; invite single use, 7 days; address inside a managed domain refused; host restriction both ways; CSRF on writes.
- [ ] Fail, implement, pass, commit.

### Task 6: Mail panel UI

**Files:** `public/js/mail-panel.js`, `public/css/mail-panel.css`, `resources/views/mail-portal/{layout,login,invite,panel}.blade.php`; test `MailPanelPageTest.php`.

**Produces:** `MailPanel.mount(element, {base, csrf, features, page})`. Pages: Kutular, Yönlendirmeler, Güvenlik, Alan adları, Taşıma, Paket. Tabs show Kutular, Yönlendirmeler and Güvenlik; the rest sit behind the account menu. Feature list and wording follow `resources/views/admin/comail` in the CMS.

- [ ] Every endpoint in `comail-endpoints.php` is reachable from the panel (test parses both files).
- [ ] Screens at 1440 and 390 against a fake mailcow, every page and sheet looked at, commit.

### Task 7: Reset link in the CMS (codron-co/deamon, branch from `alpha`)

- [ ] `ComailPlaneClient::passwordLink(Site $site, string $address): array{url, expires_at}`; "Şifre bağlantısı" in the mailbox row menu, shown once with copy; permission `comail.manage`; hidden when Plane answers 404 (older Plane). Tests, screenshots, commit.

### Task 8: Docs, review, trial

- [ ] `docs/modules/mail-customers.md`, `comail.md`, `ops-sites.md`, `security.md`, runbook for the `posta.codron.co` host.
- [ ] Independent review, full suite, screens, deamon-test trial of the CMS part, approval card for `alpha`.
