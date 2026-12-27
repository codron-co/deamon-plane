# Security

Kaynak plan: [plans/2026-08-13-deamon-plane.md](plans/2026-08-13-deamon-plane.md) §8.

## Trust boundary

Ops browser → **Deamon Plane** → (Coolify API | GitHub | Site agent).  
Müşteri CMS admin’i plane’e erişmez.

## v1 checklist (Task 14 — closed)

| Alan | Durum | Kural |
|------|--------|--------|
| Auth / CSRF | **done** + hybrid | Fortify session + Blade CSRF. Login rate-limited by Fortify. Theme Manifest start is a CSRF POST; GitHub GET callbacks use one-time session `state` (not a Blade CSRF token). |
| Coolify / GitHub secret | **done** + hybrid | Encrypted columns; never rendered after save; [token-rotation.md](runbooks/token-rotation.md). Theme App: Manifest conversion stores PEM / `client_secret` / `webhook_secret` on `github_settings`; PAT lives on `theme_git_connections.token` only. |
| Coolify deploy webhook | **done** | HMAC raw body **or** query `token`/`secret` (`hash_equals`); empty secret rejected; `X-Coolify-Signature` |
| GitHub theme webhook | **done** | Distinct App-level secret (≠ Coolify); `X-Hub-Signature-256`; empty rejected; throttle 60/min; route by `installation.id` → connection |
| Site agent | **done** | Per-site HMAC; `{timestamp}.{nonce}.{rawBody}`; headers `X-Deamon-*`; clone_token never logged |
| Hostinger mail | **done** | Token encrypted on `mail_servers`; never sent to CMS/Blade; reverse HMAC `/internal/site/v1/mail`; audit omits passwords |
| Tema | **done** + hybrid | Connected GitHub user/org installs only (Plane picker); auto-update default **off**; no ZIP in Plane UI. Catalog is not a single `GITHUB_ORG` lock. |
| Channel downgrade | **done** | Confirm + version gate; backup reminder copy on the form |
| Plane erişimi | **done (docs + optional IP)** | `OPS_IP_ALLOWLIST` middleware; Coolify/VPN/SSO in [deploy-plane.md](runbooks/deploy-plane.md). SSO not mandatory in v1. |
| `APP_DEBUG` | **done** | Compose + Dockerfile force `false`; `ProductionDebugGuard` throws if production + debug |
| Audit | **done** | Create/provision/switch/domain/deploy/theme assign/update/activate/sync/auto-update; secrets omitted from `before`/`after` |
| Confirm | **done** | Destroy, channel leave-main, theme activate/assign-activate, theme git disconnect — `PlaneConfirm` (`window.confirm` yok) |
| Rate limits | **done** | Fortify login; `/webhooks/coolify` + `/webhooks/github` throttle 60/min |
| Secret leakage tests | **done** | Settings, Coolify webhook, GitHub webhook, `SecretRedactor` unit |
| Super Admin actions | **done** (2026-09-24) | Gate `ops.danger` (`User::canRunDangerousOps`): hard delete (single, and bulk with explicit ids, at most 10, never "all matching the filter"), live agent secret rotate, Coolify connection credentials and delete, Cloudflare account update/delete and zone delete, theme git disconnect, Deamon Git disconnect and PAT clear, DeskRon settings, platform SMTP login, mail server update/delete. Operators keep everything reversible. Test: `tests/Feature/Security/DangerousActionsRoleTest.php` |
| In-use protection | **done** (2026-09-24) | A Coolify connection, Cloudflare account or zone that a site (archived included) still uses cannot be deleted |
| Instagram OAuth broker | **done** (2026-10-16) | Public `/instagram/connect` + `/instagram/callback` (exempt from ops IP allowlist, throttle 30/min). Connect link signed by the site's agent secret over `instagram-connect\n{site}\n{return}`, ±600 s, single-use nonce, `return` must be one of the site's own https hosts; callback state is session-bound (HMAC `app.key`, 20 min). App secret encrypted on `instagram_settings` (Super Admin), never sent to sites; only the per-account token goes to the site over the signed agent. [instagram-oauth.md](modules/instagram-oauth.md) |
| Search Console connection | **done** (2026-12-23) | One Google account, scope `webmasters` (read, submit sitemaps). A site can only submit `https://{its own host}/sitemap.xml`. Client secret and tokens encrypted on `search_console_settings` (Super Admin), never sent to sites or written to cache, audit or logs. Session-bound single-use `state`. A site gets only the data of its own host: the host must prove that it holds the site's agent secret (random challenge; Plane sends it no signature), Plane picks the property and filters every query ([search-console.md](modules/search-console.md)) |
| Site assistant | **done** (2026-12-26) | No lasting key: a signed claim returns a key for one request of one site, 15 minutes, 60 at most. Never stored, queued, cached or logged in Plane; the site keeps only its hash. The address is built from the site record, redirects are not followed, every answer is allowlisted. Super Admin switch per site and a stop for all, read from the database at every step ([site-assistant.md](modules/site-assistant.md)) |
| Site assistant worker | **done** (2026-12-26) | Model key in the server environment only, read per call, never stored, shown or logged; provider error texts become Plane's own codes. Worst case of every call booked under a lock before it is made; $50 a month is a constant no setting passes. Off by default, Super Admin only. Tool calls go to the claimed address only, whatever the model or the site writes. The conversation is not stored ([site-assistant.md](modules/site-assistant.md#worker)) |
| SEO Pro providers | **done** (2026-12-25) | Keys of DataForSEO, OpenAI, Gemini, Anthropic, Perplexity and PageSpeed encrypted on `seo_pro_providers` (Super Admin), never returned to a screen, site, audit row or log; provider error texts become Plane's own codes. A site is measured on its own proven host only. Credits per site and daily dollar caps (per site and for all) are reserved under a lock before the call. No redirects, bounded time and size, every value typed before it leaves Plane ([seo-pro.md](modules/seo-pro.md)) |
| Push gateway keys | **done** (2026-12-23) | Apple and Google push keys encrypted on `push_credentials` (Super Admin), uploaded as a file, never returned to a screen, API, MCP, audit row or log. The app a site may notify comes from Plane's record, not from the request; device tokens and texts are not stored. See [modules/push-gateway.md](modules/push-gateway.md) |
| Instagram live login | **done** (2026-12-23) | Facebook Login for the live check: one-time ticket (10 min) issued to the signing site, session-bound single-use state, return only to the site's own hosts, account always picked on a page naming the site. App secret and tokens encrypted, never on a screen, in an answer, audit row or log; a site reads only its own connection. Meta's deauthorize and data deletion callbacks delete at once. [instagram-live.md](modules/instagram-live.md) |
| Target change | **done** (2026-09-24) | A new Coolify URL or SMTP host/port needs the token/password again; a stored secret is only sent to the stored target |

## Blast radius

- Plane ele geçirilirse → tüm Coolify fleet riski → token least-privilege + host izolasyonu kritik.
- Plane kendi Coolify Compose stack’inde (ayrı MySQL/Redis); müşteri siteleriyle paylaşmaz. `APP_DEBUG=false`.
- Tek Mailcow (ayrı sunucu) ele geçirilirse → mail domain’leri; plane ile aynı host’ta tutma. Mailcow API is **not implemented** (Coming soon in UI). Hostinger mail tokens live only in Plane; a compromised CMS site cannot mint Hostinger calls without the site HMAC secret, and even then only for that site’s assigned order.

## Residual / hybrid

- Coolify Notifications webhook POSTs are **unsigned** — Plane accepts `?token=` matching the webhook signing secret. HMAC remains preferred when a signer exists. `PollDeploymentJob` remains the backup.
- Agent secret inject after import is still **manual**.
- Live GitHub App Manifest + install is an operator step (catalog + tests do not require live credentials). Manifest needs a public Plane URL; PAT fallback is local/dev only. State/CSRF on Manifest and install callbacks. `clone_token` is the connection’s installation token — PAT is never sent to a site.
- Theme GitHub credentials moved Settings paste → Themes Manifest (2026-09-10). Plane connect/sync is shipped. CMS **1.2.7** already accepts any github.com `{owner}/{repo}` for `source=git` (ZIP/ssh/non-github still 422).
- Live Plane Coolify deploy (Task 15) is optional/high-risk if the spike app is unhealthy — prefer the UI checklist.
- **IMAP migration target (DNS rebinding).** A customer names the IMAP server a migration copies from, and the mail server connects to it. Plane allows ports 143 and 993 only and refuses a host with any address that is not public (`PublicMailHost`: private, loopback, link-local, CGNAT, multicast, reserved, IPv4 inside IPv6). It cannot pin the address: mailcow stores the name and imapsync resolves it again on every run, so whoever controls the DNS can point it inside later. The remaining risk is a connection from the imapsync container to an internal IMAP port and the error text of the job; the API does not return that text beyond `success` and `exit_status`. **In place since 23.12.2026** (service `comail-imapsync-engeli` on the mail server; undo: `/usr/local/sbin/comail-imapsync-engeli geri-al`): a rule in the network namespace of dovecot-mailcow, on its `OUTPUT` chain, that applies only to the uid imapsync runs as (`nobody`, 65534) and closes the private, loopback, link-local, CGNAT, multicast and reserved ranges of IPv4 and IPv6. Open by need: `127.0.0.1:143` and `::1:143` (imapsync writes to `localhost`) and Docker's resolver `127.0.0.11`, so a name that points at loopback reaches CoMail's own IMAP port and nothing else. The `DOCKER-USER` chain does not fit: it cannot tell imapsync from dovecot and does not see loopback inside the container.
