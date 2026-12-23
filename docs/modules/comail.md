# CoMail (shared mailcow)

CoMail is the customer-facing name ("E-posta" in Turkish UI) of the shared mailcow server on main.codron (`https://mail.codron.co`). Customers never see "mailcow". Plane holds the mailcow API key, enforces package limits, writes DNS and proxies every mailbox operation for the CMS `comail` module. The CMS never sees the key.

Contract (shared with the CMS repo): `C:\www\tek-seferlik-isler\comail\CONTRACT.md` (v1, 2026-10-26) and `CONTRACT-v2.md` (billing + webmail SSO, see [v2](#v2-billing-and-webmail-sso)). Hostinger mail ([mail-servers.md](mail-servers.md)) keeps working unchanged next to it.

Customers without a Deamon site use the same packages, domains and endpoints: [mail-customers.md](mail-customers.md). Their domain rows carry `mail_active` (false = the domain is off in mailcow) like every other site's.

## Data

| Table / column | Meaning |
|---|---|
| `mail_servers.provider = mailcow`, `base_url`, `mail_hostname`, `api_token` (encrypted, hidden) | The CoMail server. `MailServer::comail()` = first enabled mailcow server with key + base URL. `mail_hostname` empty = host of `base_url`. |
| `mail_packages` | Limits: `mailbox_limit`, `storage_mb` (total per site, all domains), `mailbox_max_quota_mb`, `alias_limit`, `domain_limit` (null = any own domain), price (`price_monthly`, `currency`), `is_default` (exactly one), `is_active`, `sort`. The migration seeds **Ücretsiz** (`free`, default: 1 box, 1024 MB, 10 aliases) and two inactive examples **Başlangıç** (`starter`) and **İş** (`business`). `MailPackage::default()` recreates a default if every row was removed. |
| `sites.mail_package_id` | Null = default package. |
| `sites.comail_configured_at` / `comail_configure_failed_at` / `comail_configure_error` / `comail_configure_message` | Last CMS configure push outcome (same pattern as `mail_configure_*`). |
| `site_comail_domains` | `domain` (unique across sites), `is_primary`, `status` (pending / active / failed), `mailcow_synced_at`, `dkim_selector`, `dkim_txt`, `mx_active_at`, `dns_checked_at`, `dns_check` (json), `last_error`, `rate_limit_override`, `rate_limit_applied`, `rate_limit_notified_at` (see [Send limits](#send-limits-2026-12-22)). |
| `mail_packages.rate_limit_per_hour` | Recipients per hour for each domain of the package. |
| `comail_rate_limit_events` | One row per refused send: domain, time, fingerprint. No address, subject or content. 90 days. |

## Services (`app/Services/Comail`)

- `MailcowClient`: thin HTTP client (`{base_url}/api/v1`, header `X-API-Key`, 15 s timeout, `ops.comail.timeout_seconds`). mailcow answers writes with HTTP 200 and `[{type, msg}]`; any `danger`/`error` element throws `MailcowException` with mailcow's translation key (`providerKey`), mapped to Turkish by `ComailErrors`. 401/403/5xx and non-JSON throw too. Logs carry method, path (addresses redacted) and status only.
- `ComailLimits`: package lookup, mailcow domain ceilings (`mailboxes`, `quota` = storage, `maxquota`, `defquota = min(1024, max)`, `aliases`), usage, and the checks (`limit_mailboxes`, `limit_storage`, `limit_aliases`, `limit_domains`). New mailbox quota default = `min(remaining storage, mailbox_max_quota_mb)`.
- `ComailDomainProvisioner`: `ensure()` creates or re-syncs the mailcow domain with the package limits, then DKIM. **`add/domain` already creates the DKIM key** (selector `dkim`, 2048) and answers two success elements; a later `add/dkim` answers danger (`dkim_domain_or_sel_invalid`), so the provisioner reads `GET /get/dkim/{domain}` first and only adds a key when it is empty. `eligibleHosts()` = the site's non-temporary, non-www hosts that are not preview hosts under the Plane wildcard domain (`codron.co`) and not on a shared demo / test zone (`ops.cloudflare.shared_zones`, default `sitedemo.tr`, `testdomain.tr`). So a demo site is never enrolled automatically (create, provision success, `ops:comail-enroll`) or by hand; a row enrolled there earlier counts as unmanaged DNS (`ComailDns::zoneFor()` is null): "DNS uygula" / activate answer 422 and nothing is written or deleted.
- `ComailDirectory`: one site's view (domains, mailboxes, aliases). Every address/alias/sync job is checked against the site's own CoMail domains (plus its share group's with `shared: true`, see [Shared mail group](#shared-mail-group-ortak-posta-grubu)); a mailbox's internal alias row (address = goto) is not listed.
- `ComailDns`: plan / apply / activate / check (below). `DnsResolver` interface (`NativeDnsResolver` wraps `dns_get_record`; tests bind a fake).
- `ComailSiteConfigurer` + `ConfigureSiteComailJob` + `ReconcileComailPushJob` (hourly, :35).
- `ComailMailboxService`: mailbox create shared by the CMS API (`POST /mailboxes`) and the ops/MCP launch route (`POST /sites/{site}/comail/mailboxes`): quota from the package of the site that owns the domain (`quotaForNewMailbox`), mailcow `add/mailbox`, optional welcome mail. The caller checks that the domain is reachable and the address is free, and never echoes, logs or audits the password. `generatePassword()` (16 chars: upper, lower, digit, one of `!#%*-_+=`) is also used by H-Posta migration and the ops bulk page.
- `ComailCollector`: the Toplayıcı (catch-all and outgoing copy, see [Toplayıcı](#toplayıcı-catch-all-and-outgoing-copy-2026-12-09)): `state()`, `setCatchAll()`, `assertOwnTargets()`, `copies()` / `addCopy()` / `updateCopy()` / `deleteCopy()`.
- `MailcowClient` BCC maps: `bccMaps()` (`GET /get/bcc/all`, filtered client side), `addBcc(local_dest, bcc_dest, type = sender, active = 1)`, `editBcc(id, attr)` (`bcc_dest`, `active`, `type`), `deleteBcc(ids[])`.
- `ComailAutoreply`: builds the sieve prefilter (`script_desc = comail-autoreply`): `require ["vacation","date","relational"]; vacation :days 1 :subject "…" "…";`, optionally inside `if allof(currentdate :value "ge" "date" "Y-m-d", currentdate :value "le" …)`. User text only lands in quoted strings with `\` and `"` escaped and control characters removed; the settings read back come from a base64 JSON comment on line 1.
- `ComailForward`: a mailbox forward (`POST /aliases` with a mailbox's own address) as a sieve **postfilter** (`script_desc = comail-forward`), not a mailcow alias. mailcow facts: every mailbox already owns the alias row `address = goto`, so a second one is `is_alias_or_mailbox`; with the address among the targets ("keep a copy") `add/alias` skips it and still answers `Task completed`. Keep a copy = `redirect :copy`, else `redirect`; mail with `X-Spam-Flag: YES` is not forwarded. mailcow keeps one active filter per mailbox and type: the auto-reply is the prefilter, and a forward is refused (422) while another active postfilter exists. Postfilters run after the user's own webmail filters, so mail such a filter moves to a folder is not forwarded. Listed by `ComailDirectory::aliases()` with id `f<filter id>` and counted in `alias_limit`.

## Enrollment

`EnsureComailDomainJob(site, domain, primary)` (idempotent, unique per site+domain): mailcow domain + limits + DKIM → DNS on Plane-managed zones (MX only on a fresh domain) → audit `comail.domain_enrolled` → CMS configure push.

Dispatched automatically (only when `MailServer::comail()` exists, primary domain only, never a temporary/preview host, never a domain another site owns):

- `SiteController::store()` after the transaction.
- `SiteProvisioner::markSucceeded()` before the success audit (the Cloudflare zone exists by then).

Existing sites: `php artisan ops:comail-enroll --site=<slug> [--site=…] | --all [--dry-run]`. Without `--dry-run` it queues the jobs 15 s apart; `--dry-run` only lists. It never runs on its own and never replaces an existing MX.

## DNS

For domain D (all DNS only, `proxied: false`), mail host H = `mail_hostname` (`mail.codron.co`):

| Key | Record |
|---|---|
| `mx` | MX D → H, priority 10 |
| `spf` | TXT D `v=spf1 mx a:H ~all` |
| `dkim` | TXT `dkim._domainkey.D` = `dkim_txt` |
| `dmarc` | TXT `_dmarc.D` `v=DMARC1; p=none` |
| `cname_mail`, `cname_autodiscover`, `cname_autoconfig` | CNAME `mail.D` / `autodiscover.D` / `autoconfig.D` → H |
| `srv_autodiscover` | SRV `_autodiscover._tcp.D` 0 1 443 H |

- Zone lookup: the site's Cloudflare account first, then every enabled account; longest covering zone (`CloudflareHostname::zoneCandidates`). Result cached 10 min for `dns_managed`.
- **Apply** (managed zones only, else 422 `validation_failed`): DKIM upserted; CNAMEs/DMARC/SRV only when the name has no record; MX + SPF only when D has **no MX at all**. On such a fresh domain an existing SPF keeps its senders (`mx a:H` is inserted after `v=spf1`).
- **Activate** (explicit, managed zones only): deletes every non-CoMail MX, adds CoMail's, replaces the SPF (exactly one remains), points `autodiscover`/`autoconfig` to H (CNAME updated, other record types at that name replaced), then the rest as in apply; sets `mx_active_at`.
- **Check**: resolves every record → `ok` / `missing` / `different` (+ `current`). MX → H sets `mx_active_at`; MX elsewhere clears it; no answer leaves it.
- Non-Cloudflare zones are never written; the plan is returned for manual entry.
- `CloudflareZoneService::upsertTemplate()` leaves the template's mail rows (Hostinger MX/SPF/DKIM CNAMEs/DMARC) out while a CoMail server exists, so new zones get CoMail MX instead. Existing zones are not touched.

## Plane → CMS configure

`POST {agent_base_url}/internal/control/v1/comail/configure` (`ControlPlaneAgentContract::comailConfigurePath()`), same HMAC and compact JSON as `mail/configure`, no key/token fields:

```json
{"enabled":true,"provider":"comail","site_id":"<ULID>","plane_base_url":"<APP_URL>","webmail_url":"https://mail.codron.co"}
{"enabled":false,"provider":null,"site_id":"<ULID>","plane_base_url":"<APP_URL>"}
```

Enabled while a CoMail server exists and the site has an active CoMail domain. Queued (`ConfigureSiteComailJob`, one retry on 429/connection like the Hostinger job); outcome on the `comail_configure_*` columns; the hourly reconcile re-pushes sites whose push failed or never happened. Saving/deleting the CoMail server re-queues every enrolled site.

## CMS → Plane API (`/internal/site/v1/comail/*`)

Auth exactly like `/internal/site/v1/mail/*`: `X-Deamon-Site` + HMAC with that site's agent secret (`EnsureSiteMailSignature`), 60/min **per site** (`throttle:site-comail`, keyed by `X-Deamon-Site`, because every CMS calls from the same Coolify host IP). JSON in/out.

Errors: `{"ok":false,"error":"<code>","message":"<Turkish>"}`: 422 `validation_failed`, `limit_mailboxes`, `limit_storage`, `limit_aliases`, `limit_domains`, `domain_not_owned`, `domain_has_mailboxes`, `comail_not_configured`, `provider_error`, `domain_not_in_comail` (H-Posta), `target_not_owned`, `mailbox_not_owned`, `limit_alias` (Toplayıcı); 404 `not_found`; 409 `copy_exists` (Toplayıcı); 502 `provider_unreachable`; 401 `unauthorized` (signature).

Success bodies carry `"ok": true`. A single object (mailbox, alias, migration) is returned **flat and also under its name** (`{ok, address, …, mailbox: {address, …}}`), so either `json.address` or `json.mailbox.address` works. The domain row is flat only (its `domain` field is the name).

| Method | Path | Body | Response |
|---|---|---|---|
| GET | `/overview` | – | `package{name,slug,mailbox_limit,storage_mb,mailbox_max_quota_mb,alias_limit,domain_limit}`, `usage{mailboxes,aliases,domains,storage_allocated_mb,storage_used_bytes}`, `webmail_url` (Roundcube at the web root: the primary (else first) active CoMail domain's own `https://mail.D` when `ComailWebmailHost` finds it usable, else `{base}`), `panel_url` (`{base}/?panel=1`: mail user panel — spam filter, app passwords, 2FA), `client{imap,pop3,smtp,smtp_alt,managesieve}`, `domains[{domain,is_primary,status,mx_active,dns_managed,webmail_url}]` (`https://mail.D` once MX is on CoMail, unless the last DNS check saw the `mail.D` CNAME missing or different; else null), `available_domains[]` |
| POST | `/domains` | `{domain}` | domain row, 201 (`domain_not_owned`, `limit_domains`; an already active own domain answers 200) |
| DELETE | `/domains/{domain}` | – | `{ok:true}` (primary → `validation_failed`; mailboxes → `domain_has_mailboxes`) |
| GET | `/domains/{domain}/dns` | – | `{domain,dns_managed,mx_active,records[{key,type,name,value,priority?,status,current?}]}` (fresh check) |
| POST | `/domains/{domain}/dns` | – | apply, same shape |
| POST | `/domains/{domain}/activate` | – | activate, same shape |
| GET | `/mailboxes` | – | `{mailboxes[{address,local_part,domain,name,quota_mb,used_bytes,percent,messages,active,must_change_password,created_at,last_login_at}]}` (ISO 8601 dates) |
| POST | `/mailboxes` | `{local_part,domain,name?,password,quota_mb?,force_password_change?,send_welcome?}` | mailbox, 201. Password 6–128 chars (mailcow's own minimum), no complexity rule. The same 6–128 rule applies to `PATCH` and bulk `password`. `force_password_change` (default false) sets mailcow `force_pw_update` on create. `send_welcome` (default true) queues the welcome mail (see "Welcome mail"); audit `comail.mailbox_created` carries `welcome_mail: bool`. |
| PATCH | `/mailboxes/{address}` | `{name?,password?,quota_mb?,active?,force_password_change?}` | mailbox. `force_password_change` sets mailcow `force_pw_update`; left out, the flag is untouched. |
| POST | `/mailboxes/bulk` | `{action: activate\|deactivate\|delete, addresses[]}`, `{action: quota, addresses[], quota_mb}` or `{action: password, passwords[{address,password}], force_password_change?}` (max 100) | `{results[{address,ok,error?,message?}]}`. A bad request (weak password, unknown action, `quota_mb` missing or below 1 for `quota`) changes nothing; after that each address is done alone and a foreign or missing one is `not_found`. `quota` (2026-11-23) runs the same package check as `PATCH quota_mb` (`ComailLimits::assertQuotaChange`) per row: a row over the per-mailbox cap (`mailbox_max_quota_mb`) or the package storage is `ok:false` with `error: limit_storage` (or `validation_failed`) and the Turkish message, the other rows still go through. Rows run in order and each applied quota is written into the request's directory cache (`ComailDirectory::rememberQuota`), so the storage check of later rows counts it: the first boxes that fit get the quota, the rest fail. Shrinking a box is always allowed. Audit `comail.mailbox_updated` `{changed: [quota_mb], quota_mb, bulk: true}`. The Super Admin page does not offer `quota` (`ComailMailboxActions::OPS_ACTIONS`). |
| DELETE | `/mailboxes/{address}` | – | `{ok:true}` |
| GET / PUT | `/mailboxes/{address}/autoreply` | `{enabled,subject,body,starts_on?,ends_on?}` (Y-m-d; subject/body required when enabled) | `{enabled,subject,body,starts_on,ends_on}` |
| GET | `/aliases` | – | `{aliases[{id,address,goto[],active,kind:alias|forward|catchall}]}` |
| POST | `/aliases` | `{address,goto[]}` (`local@D` or `@D`) | alias, 201. A new catch-all (`@D`) needs every `goto` to be one of the site's own mailboxes, else 422 `target_not_owned` (2026-12-09); normal forwards to outside addresses are unaffected. A mailbox's own address creates a forward (`ComailForward`, id `f<n>`; its own address in `goto` = keep a copy). A row mailcow did not store → 502 `provider_error`, never a made-up 201. |
| PATCH / DELETE | `/aliases/{id}` | `{goto?,active?}` | alias / `{ok:true}`. On a catch-all a changed `goto` must be own mailboxes (422 `target_not_owned`); an older outside target stays while only `active` changes. |
| GET / PUT / POST / PATCH / DELETE | `/collector…` | | Toplayıcı, see [below](#toplayıcı-catch-all-and-outgoing-copy-2026-12-09) |
| GET | `/migrations` | – | `{migrations[{id,mailbox,host,port,user,security,active,running,last_run_at,success,exit_status}]}` |
| POST | `/migrations` | `{mailbox,host,port,user,password,security:SSL|TLS|PLAIN}`; port 143 or 993 | migration, 201; `422 host_not_found`, `host_not_public`, `limit_migrations` |
| DELETE | `/migrations/{id}` | – | `{ok:true}` |
| GET | `/migrations/hposta` | – | `{available, mailboxes[{id,email,domain,in_comail,migration_id}]}` |
| POST | `/migrations/hposta` | `{mailbox_ids[]}` | `{results[{email,ok,error?,message?,password?}]}` |

### Migration target and number

mailcow opens the IMAP connection, so `PublicMailHost` resolves the host (A and AAAA) first and refuses it when it has no address or any address that is not public ([security.md](../security.md)). Active jobs: 3 per mailbox; per site twice the package's mailboxes, at least 5. A job counts until it is deleted. The H-Posta one-click migration has a fixed host and at most one job per mailbox, and is not capped.

### One change at a time per package

`ComailPackageLock` runs the package check and the write under one cache lock per site, the one that owns the domain: mailbox create (also H-Posta), quota change, bulk quota, alias/forward, new catch-all, new domain, migration. A second request waits `ops.comail.lock_wait_seconds` (5), then gets `409 busy`. The lock is not re-entrant: take it around the check and the write only. Plane's own enrolment of a primary domain is not counted and takes no lock.

### H-Posta one-click migration

For sites still bound to Hostinger mail (`mailServer` is a ready Hostinger server and `mailDomains()` is not empty). `GET` lists the H-Posta boxes of every bound domain (`HostingerMailClient::listAllMailboxes`); `in_comail` = a CoMail mailbox with the same address exists, `migration_id` = its sync job. `available:false` with an empty list without a binding.

`POST`: every id must be one of the site's H-Posta boxes (else 404 `not_found`) and every box's domain must already be a CoMail domain (else 422 `domain_not_in_comail`, nothing changed). Then, one box at a time: package limits first (so a full package never leaves a changed H-Posta password), a generated 16-character password (upper, lower, digit, one of `!#%*-_+=`) is set on H-Posta (`changePassword`) and on CoMail (create with the default quota, or edit the existing box), and a sync job `imap.hostinger.com:993 SSL` with that address and password is added unless one exists for the address. The password is returned **once** in that item's result (also when a later step failed, since the H-Posta password already changed) and is never stored, logged or audited (`comail.hposta_migrated` records email, ok, error).

## Mail security (v3)

Contract: `C:\www\tek-seferlik-isler\comail\CONTRACT-v3-security.md`. Already live on the server (not Plane's job): ClamAV, rspamd, the `dmarc@` / `tlsrpt@codron.co` report aliases, `ADDITIONAL_SAN` with `mta-sts.*`.

- **Local mode** = CoMail receives the domain's mail (`mx_active_at` set, or no MX at all). **Relay mode** domains (MX still elsewhere) keep exactly the v1 DNS set; their security checks are `not_applicable` except SPF/DKIM.
- Records (`ComailSecurityRecords`, written by `ComailSecurity::writeRecords()` from `ComailDns::write()` whenever CoMail receives the mail; also listed in the DNS plan of local domains as `mta_sts`, `mta_sts_txt`, `tls_rpt` for manual zones):
  - `_dmarc.D` TXT `v=DMARC1; p=<dmarc_policy>; rua=mailto:dmarc@codron.co; fo=1`. An existing record is merged: policy set, CoMail's `rua` added next to the customer's, `fo=1` only when no `fo`, other tags kept. A **customer** record (no CoMail `rua`) with a stricter policy than requested is never touched and reports `different`; Plane's own record may go either way.
  - `mta-sts.D` A `ops.comail.mail_ipv4` (31.97.79.49, DNS only) and `_mta-sts.D` TXT `v=STSv1; id=<mta_sts_id>` — only after the mailcow policy exists and only when `mta-sts.D` is free or already ours (a customer's own policy host stays).
  - `_smtp._tls.D` TXT `v=TLSRPTv1; rua=mailto:tlsrpt@codron.co` when D has no TLS-RPT record.
  - `D._report._dmarc.codron.co` TXT `v=DMARC1` in Plane's codron.co zone (external report authorization; `report_auth_at`). Not needed for codron.co and its subdomains. Removed when the domain leaves CoMail.
- **Wildcard guard** (same rule as #29): before writing, every hostname-like ancestor below the zone apex (D itself for `mta-sts.D`, `_dmarc.D`, …) gets the parent wildcard's A/AAAA/CNAME pinned (`ComailDns::pinWildcardAddress`). Underscore labels are skipped.
- **mailcow MTA-STS policy**: `POST /add/mta-sts {domain, version: STSv1, mode: testing, mx: <mail host>, max_age: 86400, active: 1}` once per domain (`mta_sts_id` = Plane's YmdHis). mailcow has no read route; an existing policy answers danger with a duplicate-entry SQL text and counts as present (ops' mode is kept). Also created when a DNS check first sees the MX on CoMail (unmanaged zones).
- **Rate limit**: `add/domain` sends the domain's send limit (`rl_value`, `rl_frame = h`). `edit/domain` never sends rate-limit keys. See [Send limits](#send-limits-2026-12-22).
- `GET /security` runs a fresh DNS check per active domain (cached 60 s, `ComailDns::check()` clears the cache). `mta_sts` is `ok` only when both records are right **and** `https://mta-sts.D/.well-known/mta-sts.txt` answers `version: STSv1` over valid TLS.

| Method | Path | Body | Response |
|---|---|---|---|
| GET | `/security` | – | `{domains[{domain, mode: local|relay, dns_managed, checks{mx,spf,dkim,dmarc,mta_sts,tls_rpt: {status: ok|missing|different|not_applicable, current?, expected?}}, dmarc_policy, rate_limit{value,frame}}], antivirus: true, spam{default_score: "8,15"}}` |
| POST | `/domains/{domain}/dmarc` | `{policy: none|quarantine|reject}` | the domain's security row. 422 `dns_not_managed` (zone not in Plane's Cloudflare), `validation_failed` (relay mode, bad policy) |
| GET / PUT | `/mailboxes/{address}/spam` | `{level: relaxed|normal|strict}` | `{level (or custom), score{low,high}, allow[{id,value}], block[{id,value}]}` — relaxed 10/20, normal 8/15, strict 5/10 (mailcow `spam-score` "low,high") |
| POST | `/mailboxes/{address}/spam/{allow|block}` | `{value}` (`user@x.com`, `*@x.com`; `@x.com` / `x.com` become `*@x.com`) | same, 201 |
| DELETE | `/mailboxes/{address}/spam/{allow|block}/{id}` | – | same (only the mailbox's own entries; mailcow also lists domain-wide ones, they are hidden) |
| GET | `/quarantine` | – | `{items[{id, mailbox, sender, subject, score, virus, created_at}]}` (recipient in the site's domains, newest first, max 200) |
| POST | `/quarantine/{id}/release` | – | `{ok:true}` (`edit/qitem action=release`) |
| DELETE | `/quarantine/{id}` | – | `{ok:true}` (`delete/qitem [id]`) |

Audit: `comail.dmarc_policy`, `comail.spam_level`, `comail.spam_list`, `comail.quarantine_release`, `comail.quarantine_deleted`.

mailcow shapes verified live (2026-10-26, version 2026-10): `get/spam-score/{a}` → `{"score":"8,15"}` (server default when none); `get/rl-domain/{d}` → `{"value":"1000","frame":"h"}` or `{}`; `get/policy_*_mailbox/{a}` → `[{object, value, prefid}]` or `{}`; `get/quarantine/all` → `[{id, qid, subject, virus_flag (LOCATE position, 0 = clean), score, rcpt, sender, action, created (unix), notified}]`; no `get/mta-sts` route.

## Send limits (2026-12-22)

The whole server sends about 300 messages an hour, so one domain must not fill the line. The limit of a domain is `site_comail_domains.rate_limit_override ?? mail_packages.rate_limit_per_hour` (`ComailRateLimits::effective()`). The migration changed packages still at the old default of 300: Ücretsiz 10, Başlangıç 20, İş 40, a package with slug or name Kurumsal / corporate / enterprise 60 (it is not created when missing).

**How mailcow counts** (mailcow 2026-12 source, rspamd 4.3.2):

- Per **recipient**, not per message (`ratelimit.lua`: `bincr = nrcpt`). Only mail sent after a login counts.
- One bucket per envelope-sender domain, shared by all its mailboxes. A limit on a mailbox **replaces** the domain limit for that mailbox (`rspamd.local.lua`, `DYN_RL_CHECK`: the domain is read only when the mailbox has none); the two are not added up.
- Leaky bucket: up to the limit at once, then it empties at limit per hour. A message with more recipients than the limit is refused every time, so on a package with 10 a message to 11 people normally never leaves.
- A refused send gets a temporary error (4xx); a mail client may try again and is then counted again.

**Writing.** A new domain always gets its limit with `add/domain`. Existing domains are written (`POST /edit/rl-domain`, `{items:[domain], attr:{rl_value, rl_frame:"h"}}`; value 0 would remove the limit and is refused in `MailcowClient`) only with `COMAIL_RATE_LIMITS_ENFORCED=true` (`ops.comail.rate_limits_enforced`, default off). Then a package edit, a package change of the site and an override apply through `ApplyComailPackageJob`. Off: overrides are stored but not written, and `--apply` refuses.

`php artisan ops:comail-rate-limits [--domain=] [--apply]` compares every active Plane domain with its package. Without `--apply` mailcow is not written. Domains Plane does not know are never touched.

**Hand-set limits.** Without an override a domain is managed when mailcow has no limit, the old 300/h, the package value, or the last value Plane wrote (`rate_limit_applied`). Anything else is "elle ayarlı" and skipped; to take it over, enter an override. A dry run notes domains that already equal their package in `rate_limit_applied`, so a later package change still reaches them: run it once after the deploy, **before** editing a package value.

**Detection.** `CollectComailRateLimitHitsJob` (every 10 minutes, also with the switch off) reads the newest 1000 rows of `GET /get/logs/ratelimited/{n}` (Redis `RL_LOG`, written by mailcow's `pipe_rl.php`). The client drops recipient, subject, IP and From header; only domain, time and a SHA-256 fingerprint are stored, so a row read twice counts once. Operators get at most one mail a day per domain (`comail_rate_limited`: platform mail default recipient + Plane users who did not opt out). The site's own recipient gets nothing and no mailbox is closed.

## Welcome mail (Hoş geldin e-postası, 2026-11-24)

A new mailbox gets one setup guide, sent to the mailbox itself: "E-posta hesabınız hazır: ad@alan". Webmail button, iPhone/iPad, Android (Gmail), Outlook (desktop and mobile) as numbered steps, the server table (IMAP 993 SSL/TLS, SMTP 465 SSL/TLS or 587 STARTTLS, POP3 995, user name = full address, host = `MailServer::comailHostname()`), troubleshooting and `support@codron.co`. The password is never in the mail ("Şifrenizi hesabı açan yöneticiden alın"); with `force_password_change` it adds one note (log in on the web first and set the new password).

- **When:** `POST /mailboxes` (CMS Mail > Posta kutuları) and the ops/MCP launch route `POST /sites/{site}/comail/mailboxes` (always with `force_password_change`), both through `ComailMailboxService`. Not H-Posta migration (`hpostaMigrate` creates the box itself: those users already used the address), not `send_welcome: false`, not when platform mail is not ready.
- **Switch:** Platform mail → Notifications → "CoMail welcome mail" (`PlatformNotificationCatalog::COMAIL_WELCOME` = `comail_welcome`, scope `comail`, **default off**). Global only: `siteDefinitions()` keeps it out of the per-site override panel; the CMS ignores the key in the push.
- **Sending:** `ComailWelcome::queue()` dispatches `SendComailWelcomeMailJob` (default lane, 3 tries, backoff 60/300 s) after commit and never throws, so SMTP or queue trouble never fails the create (logged `comail.welcome_mail_*`, SMTP password redacted). The job sends `App\Mail\ComailWelcomeMail` over the `platform_ops` mailer (PlatformMailSetting SMTP, from `from_address` as "CodRon", reply-to support@codron.co).
- **Content inputs** (`ComailWelcome::data()`): webmail = `ComailWebmailHost::forDomain()` (own `https://mail.<domain>` when usable, else base URL); Outlook "finds it itself" wording only when the domain's last DNS check saw `cname_autodiscover`/`srv_autodiscover` ok and MX is on CoMail. Failed logins: mailcow netfilter bans after repeated failures; the mail says "birkaç hatalı denemeden sonra yarım saat kadar" (mailcow default ban 1800 s; the live attempt count was not read).
- **Template:** `resources/views/mail/comail-welcome/{html,text,heading}.blade.php`, Deamon mail family (CMS `mail/branded`: 560 px table, inline CSS, system font, white card, 36 px iOS-style icons, dark mode, mso tables). Images on Plane: `public/brand/codron/logo{,-white}.png`, `public/brand/mail/comail-welcome/{hero.jpg,icons/*.png}` (absolute via `APP_URL`, so Plane's public host must serve `/brand/`).
- **Preview / test:** `php artisan comail:welcome-mail ad@alan [--name=] [--force-password-change] --dry-run` writes HTML and text to `storage/app/comail-welcome/`; `--to=me@codron.co` sends one copy only to that address (works while the switch is off; never to the mailbox). `--asset-base=` changes the image host for local previews.

## Ops UI

- `/mail-servers`: provider select offers CoMail (mailcow): base URL (`https://`), mail hostname, API key (password input, never rendered). Creating a CoMail server needs `ops.danger`. **Bağlantıyı dene** = `GET /get/status/version`. The show page lists every CoMail domain. The provider of a saved server is fixed. Site mail-server selects and `mail_server_id` validation only offer Hostinger servers.
- `/mail-packages` (Posta nav group): list, create, edit, delete (`ops.write`; delete `ops.danger`, never the default or a package in use). Editing re-applies limits to every site using it (`ApplyComailPackageJob`). **Sınıra takılanlar** (`/mail-packages/limit-hits`) lists the domains that hit their send limit.
- Site detail → Infrastructure → **CoMail (E-posta)** card (`#site-comail`): package select, domain table (status, DNS `ok/total`, MX chip, send limit with a pencil for the domain's own limit), **DNS’i denetle**, **DNS uygula**, **MX’i CoMail’e geçir** (PlaneConfirm), add domain from the site's eligible hosts, **CMS’e tekrar gönder**. Gate: site `update`.
- Audit: `mail_package.*`, `mail_server.*`, `comail.package_changed`, `comail.domain_added|removed|enrolled`, `comail.dns_applied`, `comail.mx_activated`, `comail.configure_requeued`, `comail.rate_limit_changed` (override), `comail.rate_limit_applied` (written to mailcow), `comail.mailbox_*`, `comail.alias_*`, `comail.catch_all_updated`, `comail.copy_*`, `comail.autoreply_updated`, `comail.migration_*`, `comail.hposta_migrated`, `comail.access_denied`. Never a password or key.
- MCP (`RouteToolCatalog::comail()`): `set_site_mail_package`, `add_comail_domain`, `apply_comail_dns`, `check_comail_dns`, `activate_comail_mx`, `create_site_mailbox`, `set_catch_all`, `resend_comail_configure`, `create_mail_package`, `update_mail_package`, `delete_mail_package`. `get_site` carries a `comail` block; see [mcp.md](mcp.md#comail). Outgoing copies have no MCP tool.

## v2: billing and webmail SSO

Contract: `C:\www\tek-seferlik-isler\comail\CONTRACT-v2.md`. Scope is the e-mail package only; card (iyzico and/or PayTR, ops picks) and EFT; monthly and yearly.

### Data (migration `2026_10_27_100000_create_comail_billing_tables`)

| Table / column | Meaning |
|---|---|
| `mail_packages.price_yearly` | Nullable. A period without a price cannot be ordered (`price_missing`). |
| `mail_subscriptions` | One per site (`site_id` unique): package, `period` (monthly/yearly), `status` active → grace → expired (canceled unused in v2), `current_period_start/end`, `auto_renew` (always false, no stored cards). No row = default package. `sites.mail_package_id` stays the effective package. |
| `mail_orders` | `reference` `CM-XXXXXX` (PayTR `merchant_oid` = the reference without the dash), `kind` new/renewal/change, `amount`, `method` iyzico/paytr/eft, `status` pending / awaiting_transfer / transfer_reported / paid / failed / canceled / expired, `billing` json, `provider_token` (iyzico CF token or PayTR iframe token), `provider_payment_id`, `provider_payload` (whitelisted, never card data), `return_url`, `paid_at`, `confirmed_by`, `notes`, `transfer_reported_at`, `expires_at` (card 30 min, EFT 7 days). |
| `billing_settings` | Singleton `BillingSetting::current()`: iyzico (enabled, sandbox, key/secret encrypted), PayTR (enabled, test mode, merchant id, key/salt encrypted), EFT (enabled, bank, holder, IBAN, note), `vat_included`, `grace_days` (7), `distance_sales_url`. Secrets: encrypted cast + `$hidden`, never rendered back; a blank form field keeps the stored value. |
| `mail_servers.sso_secret` | Encrypted, 48 random chars generated when a mailcow server is saved. `php artisan ops:comail-sso-secret [--rotate]` prints it for the webmail configuration. |

### Behaviour (`app/Services/Billing`)

- `MailBilling::createOrder`: active package by slug, method must be in `BillingSetting::methods()` (`method_disabled`), price for the period (`price_missing`). Kind: renewal when the live (active/grace) subscription has the same package, change when another, else new. `return_url` is kept only when https and on one of the site's own hosts (domains, primary, temporary, agent host, with or without www); otherwise Plane's result page is used.
- `markPaid` (verified card result or ops EFT confirm): transaction with a row lock; an already paid order returns false (callbacks repeat). Renewal of the live same package extends from `current_period_end`; new/change starts now. Sets `sites.mail_package_id`, dispatches `ApplyComailPackageJob`, audits `comail.order_paid`. A late card payment for an expired/canceled order still activates (the money moved).
- `ExpireMailSubscriptionsJob` daily 03:55: active past end → grace; grace past end + grace_days → expired, `sites.mail_package_id = null` (only while it is still the subscription's package), limits re-applied. Pending card orders and awaiting EFT orders past `expires_at` → expired (`transfer_reported` waits for ops).
- Downgrade safety: `ComailLimits::safeDomainAttributes` sets every mailcow domain ceiling to max(current usage, package limit), so `edit/domain` never fails and nothing is deleted. `overLimit()` → `over_limit` in `GET /overview` and `GET /billing`; new mailboxes/aliases/domains are refused with the v1 `limit_*` errors; shrinking a mailbox quota is always allowed.

### Hosted checkout (public, no session/CSRF/IP allowlist: `routes/pay.php`)

| Route | Purpose |
|---|---|
| `GET /pay/{order}/{token}` (`pay.show`) | Token = HMAC(app key, order id + expiry), 48 hex. Order summary + iyzico CF `paymentPageUrl` iframe or PayTR iframe (`/odeme/guvenli/{token}`); EFT orders show the bank card. An open checkout is reused for 25 min on reload. |
| `POST /pay/callback/iyzico` | iyzico posts `token`; Plane retrieves the CF result server-to-server, checks the response HMAC, `basketId` = reference, paid price and currency, then pays or fails the order and sends the top window to `return_url?comail_order=<id>&status=paid|failed`. |
| `POST /pay/callback/paytr` | PayTR notification (set it as **Bildirim URL** in the PayTR panel): hash check (400 `bad hash`), amount check, answers plain `OK`. |
| `GET/POST /pay/{order}/{token}/done/{ok,fail}` | PayTR `merchant_ok_url` / `merchant_fail_url`: waits up to ~10 s for the notification, then hands over (`status=paid`, `failed`, or `pending` when the notification is late). |
| `GET /pay/{order}/{token}/result` | Plane's own result page (no valid return_url). |

Request/signature code is ported from the CMS gateways (`IyzicoSignatureBuilder`, `PaytrTokenBuilder`); iyzico requests send exactly the signed JSON bytes. Sandbox: `iyzico_sandbox` → `sandbox-api.iyzipay.com`; PayTR `test_mode=1`. nginx sends no `X-Frame-Options` under `/pay/` (the providers load the result pages inside their frame); Laravel sets `frame-ancestors 'self'` on the checkout page and `'self' https://www.paytr.com https://*.iyzipay.com` on the pages loaded inside the provider frame.

### Site API additions (same auth)

| Method | Path | Response |
|---|---|---|
| GET | `/billing` | `current{package{…limits, description}, period, status, period_start, period_end, grace_ends_at, auto_renew, over_limit, usage}`, `packages[{slug,name,description,mailbox_limit,storage_mb,mailbox_max_quota_mb,alias_limit,domain_limit,price_monthly,price_yearly,currency,is_default,is_current}]`, `methods[]`, `vat_included`, `bank{bank_name,account_holder,iban,note}` or null, `distance_sales_url`, `orders[]` (last 20). No subscription: `period/status/period_end` null. |
| POST | `/billing/orders` | `{package, period, method, billing{name, company?, tckn_or_vkn (10–11 digits), tax_office?, address, city, district?, phone, email}, return_url?}` → 201 card `{order, checkout_url}` / EFT `{order, bank, reference, amount, currency, expires_at}` |
| POST | `/billing/orders/{id}/transfer-reported` | `{note?}` → order (flat and under `order`) |
| POST | `/billing/orders/{id}/cancel` | pending / awaiting_transfer only (`order_not_cancellable`) |
| POST | `/mailboxes/{address}/webmail-login` | `{url, expires_in: 120}` |

Order row: `{id, reference, package{slug,name}, package_slug, package_name, period, kind, amount (number), currency, method, status, created_at, paid_at, expires_at}`. `GET /overview` also carries `over_limit` and `subscription{status, period, period_end, grace_ends_at}` or null.

### Webmail SSO

`webmail-login` deletes the mailbox's previous `CoMail tek tık giriş` app passwords, creates a new one (32 chars, imap + smtp), stores `{address, password}` encrypted in the cache under a random 64-hex token for 120 s, audits `comail.webmail_login` (address only) and returns `{host}/webmail/?_task=login&_comail_sso={token}`.

`{host}` comes from `ComailWebmailHost`: the mailbox domain's own `https://mail.<domain>` when it is usable, else the server's `base_url`. Every `mail.<domain>` pointing at mailcow serves the same Roundcube (Traefik TLS passthrough), so the token works on either. Usable = every A record of `mail.<domain>` (CNAME chain followed by the resolver, `DnsResolver`) is one of the IPs the `base_url` host resolves to (never hard-coded) **and** `GET https://mail.<domain>/webmail/` with certificate verification answers 200 or 302 within 4 s (connect and total timeout, redirects not followed). The answer is cached per server + domain: usable 30 min, not usable 10 min (`comail-webmail-host:*`). Any lookup/probe/cache error means "not usable" and never throws. Failed HTTPS probes log `comail.webmail_host_probe_failed` (info).

`POST /internal/comail/v1/sso/redeem` (webmail server only, `throttle:comail-sso` 30/min/IP): body `{token}`, headers `X-CoMail-Timestamp` + `X-CoMail-Signature` = hex HMAC-SHA256 of `{timestamp}.{rawBody}` with `sso_secret`, ±60 s → `{username, password}` once (`Cache::pull`), then 404 `not_found`; bad signature 401 `unauthorized`.

**Ops "Webmail’e gir"** (Super Admin only: `ops.danger`, checked in `ComailMailboxOpsController`; the views only hide the button). Site detail → Infrastructure → CoMail card loads a compact mailbox list after the page (`GET /sites/{site}/comail/mailboxes/panel`, site `view`: address, name, used/quota, active) and Posta → **Posta kutuları** (`GET /comail/mailboxes?q=adres|alan adı`, `ops.danger`) searches by address or domain across the CoMail domains Plane knows. Each active mailbox gets a `POST /sites/{site}/comail/mailboxes/{address}/webmail` form (CSRF, `target=_blank rel=noopener`, `throttle:comail-webmail-ops` 10/min per user): the mailbox must be on one of that site's active CoMail domains (else 404), an inactive mailbox goes back with an error, then `ComailWebmailSso::issue(..., OPS_APP_NAME)` mints the token under its own app password name `CoMail destek girişi` (so a support login never revokes the customer's `CoMail tek tık giriş` session), audits `comail.webmail_login_ops` (actor, site, address; never the token or password) and answers 302 to the webmail URL with `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. Not exposed over MCP.

**Ops mailbox page and bulk actions** (2026-10-29, contract `CONTRACT-bulk-mailboxes.md`). Posta → **Posta kutuları** (`GET /comail/mailboxes?q=&domain=&site=none|linked`, `ops.danger`, `Cache-Control: no-store`) lists every mailbox on the CoMail server (`get/mailbox/all`), also on domains that belong to no site ("Site yok"), with the "Şifre değişecek" chip for `force_pw_update`. Ticked rows go to `POST /comail/mailboxes/bulk` (`action` = `password|activate|deactivate|delete`, `mailbox_ids[]`; password: `password_mode=each` generates one per mailbox with `ComailMailboxActions::generatePassword()`, `same` uses the typed one or one generated for all; `force_password_change`). New passwords are flashed once (`comail_ops_passwords`) and shown with copy-all and a CSV download; never logged or audited. Audits `comail.mailbox_password_reset|activated|deactivated|deleted` (`source: ops`, `bulk: true`) on the domain's site, else on the CoMail `mail_servers` row. Row **Webmail’e gir** on this page posts to `POST /comail/mailboxes/{address}/webmail` (any mailbox on the server; audit on the site or the server). The CMS gets the same actions through `POST /mailboxes/bulk`.

**Must change on next login**: mailcow `force_pw_update` does not block IMAP/SMTP (phones keep working with the temporary password); the CoMail webmail plugin reads it at a normal login and locks the session on a "Yeni şifre belirle" screen until a new password is set (support/SSO logins are not locked). See the webmail plugin notes in the CoMail runbook.

### Ops

- Posta → **Posta siparişleri** (`/billing/orders`, filters status/method/site; row → detail with billing details, notes, history). Confirm EFT = `ops.danger`; cancel / mark failed = `ops.write`. Audits: `comail.order_created|paid|failed|canceled|expired`, `comail.transfer_reported`, `comail.subscription_grace|expired`.
- Posta → **Ödeme ayarları** (`/billing/settings`, edit = `ops.danger`, audit `billing.settings_updated` with `has_*` flags only). Shows the iyzico callback and the PayTR notification URL.
- Package form: yearly price. A package with orders/subscriptions cannot be deleted. Site CoMail card: subscription status, period end, grace end, link to the site's orders.
- MCP: `list_mail_orders` (read), `confirm_mail_order` (danger, `confirmed`), `cancel_mail_order` (write).

## Site SMTP from a mailbox (2026-11-26)

The CMS mail settings can send through an existing CoMail mailbox without anyone typing its password ("CoMail kutusu" mode). Plane mints a mailcow **app password** that may only send mail (`smtp_access`).

| Method | Path | Body | Answer |
|---|---|---|---|
| GET | `/smtp-senders` | none | `{senders: [{address, name, send_as: [..]}]}` (active mailboxes, own + share group) |
| POST | `/smtp-credentials` | `{address, from?}` | `201 {ok, host, port: 465, encryption: "ssl", username, password, app_name, from, send_as}`, `Cache-Control: no-store` |
| POST | `/smtp-credentials/revoke` | `{address, keep?}` | `200 {ok, revoked: n}` |

- Same auth as every site call. Middleware order: `throttle:site-comail-ip` (per IP, `ops.comail.site_api_ip_per_minute`, 1200/min) → `EnsureSiteMailSignature` (nonce claimed atomically with `Cache::add`) → `throttle:site-comail` (60/min keyed by the **verified** site, so a forged `X-Deamon-Site` header cannot use up another site's quota).
- The mailbox must be on one of the site's active CoMail domains or a share-group domain (`ComailDirectory(shared: true)`); otherwise `404 not_found` and `comail.access_denied`. An inactive mailbox answers `422 mailbox_inactive`.
- **Names**: `<primary domain> site SMTP (Deamon) <site id>.<6 hex>` (`ComailSmtpCredentials::newName`). Only names with a site id token are ever matched or deleted (ownership survives a primary-domain change); the random part makes every password unique.
- **Rotation is add-first**: `POST /smtp-credentials` never deletes. The CMS stores the new password, then calls `revoke` with `keep` = the stored `app_name`; Plane deletes the site's other SMTP passwords on that mailbox. A lost or inconsistent answer therefore leaves the old password working (the extra one is removed by the next revoke). `keep` must be the site's own name (else `422`). `revoke` without `keep` removes all of the site's SMTP passwords on the mailbox (switching mailbox or back to manual SMTP). A mailbox that no longer exists answers `revoked: 0`; one the site does not reach `404`.
- `send_as` = the mailbox address, then the same local part on every **active mailcow alias domain** of the mailbox's domain (`get/alias-domain/all`; e.g. `b2b@beyazogluotomotiv.com` → `b2b@beyazoglu.tr`, `b2b@beyazoglu.com.tr`). mailcow's sender ACL allows exactly this (postfix `mysql_virtual_sender_acl.cf`: `mailbox.username = CONCAT('%u','@',alias_domain.target_domain)` with an active alias domain). `from` (optional, default the mailbox) must be one of them, else `422 sender_not_allowed` before any password is made. SMTP login stays the mailbox (`username`). Alias domains are mailcow objects only (Plane keeps no record of them); mailcow keeps a DKIM key per alias domain.
- **Access ends, passwords go** (`RevokeComailSmtpPasswordsJob`, queued, backoff 60/300/900 s, 4 tries; a domain that fails makes the job throw and retry; after the last try `failed()` logs `comail.smtp_revoke_gave_up` and writes a `comail.smtp_revoke_failed` audit row on the site so ops delete by hand): leaving a share group (the leaver's passwords on the group's domains and the other members' on the leaver's, any domain status), **deactivating** a site (its own passwords; after activate the CMS takes a new one with "Şifreyi yenile"), **purging** a site (`Site::deleting` with `isForceDeleting`, also for an already archived site: its passwords everywhere and the group members' on its domains). **Archiving does not revoke**: an archived site keeps running and sending, restore needs nothing. When a site enrolls a mailcow domain that already exists without a Plane row (previous owner gone), `ComailDomainProvisioner::ensure` deletes other sites' (token) SMTP passwords on its mailboxes.
- The password is only in the create response (once): not logged, audited or cached. Audits: `comail.smtp_password_created` (`address`, `app_name`) and `comail.smtp_password_revoked` (`address`, `revoked`, `kept`; only when something was deleted), plus `owner_site_id` on a share-group mailbox.

## Toplayıcı (catch-all and outgoing copy, 2026-12-09)

CMS Mail > Toplayıcı collects a domain's stray mail and copies of sent mail into the site's own mailboxes (`ComailCollector`).

- **Incoming catch-all** = mailcow alias `@D` (`goto` = target). Counts against the package `alias_limit` of the site that owns the domain.
- **Outgoing copy** = mailcow BCC map, `type: sender`, `local_dest` = a full mailbox address (never a bare domain, which mailcow would also accept), `bcc_dest` = the target.
- mailcow facts: `add/bcc` `active` defaults to 0, so Plane always sends `active: 1` on create; a second map with the same `local_dest` + `type` is refused; `edit/bcc` never changes `local_dest`; BCC is applied by rspamd, so the copy is not spam scanned and a failed delivery of the copy gives no bounce or notice.

Rules (Emin, 2026-12-09):

- Targets of both catch-all and copies are only the site's own existing mailboxes: the mailboxes the site reaches in its shared view (own domains plus share-group domains, `ComailDirectory(shared: true)`). Else 422 `target_not_owned`.
- The catch-all is a domain policy: only the domain owner sets it. A share-group domain answers 422 `domain_not_owned`.
- The outgoing copy is opt-in per mailbox: the customer turns it on and off in the CMS. Never automatic anywhere and **not exposed through MCP** (KVKK).
- Existing catch-alls to an outside address are kept (not deleted) and can still be switched on and off; any target change must be an own mailbox. Also enforced on the older `POST /aliases` and `PATCH /aliases/{id}` for `@D` addresses (new catch-all or changed `goto` → 422 `target_not_owned`); normal forwards to outside addresses are unaffected.
- Alias limit error on the collector routes is `limit_alias`; the older alias route keeps `limit_aliases`.

Site API (same auth and `{ok:true, …}` / `{ok:false, error, message}` bodies as the rest of `/internal/site/v1/comail/*`):

| Method | Path | Body | Response |
|---|---|---|---|
| GET | `/collector` | none | 200 `{domains[{domain, owned, catch_all{id\|null, target\|null, active, external}}], copies[{id, mailbox, target, active}], mailboxes[]}`. `domains` = every reachable domain (own and share group); `external: true` = an older outside target (the CMS shows it read-only, on/off allowed); `target` is the comma-joined `goto`. `copies` = only `type: sender` maps whose `local_dest` is one of the site's mailboxes. `mailboxes` = the possible targets (sorted addresses). |
| PUT | `/collector/catch-all` | `{domain, target?, enabled}` | 200 `{catch_all}`. 422 `validation_failed` (also `enabled: true` with no record and no target), `domain_not_owned`, `target_not_owned`, `limit_alias`. `enabled: false` with no record = 200 no-op. On an existing outside-target record only `enabled` changes unless the new target is own. |
| POST | `/collector/copies` | `{mailbox, target}` | 201 `{copy}`. `mailbox` not own → 422 `mailbox_not_owned`; `target` not own → 422 `target_not_owned`; `mailbox` = `target` → 422 `validation_failed`; a sender map already on that mailbox → 409 `copy_exists`. |
| PATCH | `/collector/copies/{id}` | `{active?, target?}` | 200 `{copy}` (same target rules) |
| DELETE | `/collector/copies/{id}` | none | 204 |

An `{id}` that is not one of the site's copies → 404 `not_found` plus audit `comail.access_denied` (kind `copy`).

Audit (source `cms`, `actor_user_id` null, like the other CMS rows; `owner_site_id` on a share-group mailbox): `comail.catch_all_updated` (`domain`, `action` created\|updated, `target`, `active`, `before{target, active}`; nothing when unchanged), `comail.copy_created` (`copy_id`, `mailbox`, `target`, `active`), `comail.copy_updated` (+ `changed`), `comail.copy_deleted`.

### Launch routes (ops / MCP)

Both answer JSON when asked (MCP always asks): `{ok:true, message, …}` or `{ok:false, type, error, message}`. No flash values, so nothing lands in the MCP `once` field; without JSON they redirect to the site card with only a status message. Gate: site `update`.

| Method | Path (name) | Body | Response |
|---|---|---|---|
| POST | `/sites/{site}/comail/mailboxes` (`ops.sites.comail.mailboxes.store`) | `{local_part?, domain?, name?, quota_mb?}` | 201 `{created: true, mailbox{address, domain, name, quota_mb, active, must_change_password}, next}`; existing mailbox → 200 `created: false` (checked before the package). |
| PUT | `/sites/{site}/comail/catch-all` (`ops.sites.comail.catch-all`) | `{domain, target?, enabled}` | 200 `{domain, action: created\|updated\|unchanged, catch_all}`; same rules and errors as `PUT /collector/catch-all`. |

- Mailbox defaults: `local_part` `info`, `domain` the primary CoMail domain (must be one of the site's own active domains, else 422 `domain_not_owned`), `name` the site name, `quota_mb` the package default.
- Refused with 422 `free_package` on the free package (`MailPackage::isFree()` = the default package or slug `free`).
- Plane generates a 16-character password (`ComailMailboxService::generatePassword()`), writes it to mailcow with `force_pw_update=1` and keeps it nowhere: not in the answer, flash, log or audit. The site admin sets a password in the CMS (Mail > Posta kutuları > Şifre sıfırla).
- The welcome mail follows the existing switch (see [Welcome mail](#welcome-mail-hoş-geldin-e-postası-2026-11-24)).
- Audit with the acting user and `source: ops`: `comail.mailbox_created` (`address`, `quota_mb`, `welcome_mail`), `comail.catch_all_updated` (same fields as the CMS row).

## Shared mail group (Ortak posta grubu)

Sites of one company (first case: `makermach` + `makermak`) can see and manage each other's mailboxes from either CMS admin, one-click webmail login included.

- Data: `sites.comail_share_group` (nullable, 26 chars, indexed; migration `2026_10_27_300000_add_comail_share_group_to_sites_table`). Sites with the same non-null value share mailboxes.
- `ComailDirectory(site, client, shared: true)` (used by both site API controllers) covers the site's own active CoMail domains, then the active domains of the other (not deleted) sites in the group. Every mailbox, alias/forward/catch-all, auto-reply, imapsync migration, spam filter, quarantine and `webmail-login` endpoint accepts addresses on those domains, and the listings include them. Unshared callers (billing, ops) keep `shared: false`.
- Domain management stays with the owning site: add/remove domain, DNS check/apply, MX activate, DMARC policy and H-Posta migration answer `422 domain_not_owned` for a group domain (a domain outside the group stays `404 not_found`). `GET /security` lists only the site's own domains.
- Limits: a new mailbox/alias and a quota change on a domain are checked against the package of the site that owns the domain, with usage counted over that site's own domains (`ComailDirectory::forDomain()` → owner's unshared directory; `ComailLimits` always counts on `$directory->own()`). A site's overview usage, `over_limit` and billing stay about its own package.
- `GET /overview` `domains[]`: own rows carry `shared: false`; group rows follow them with `shared: true`, `owner_site` (the owner's name) and `is_primary: false`. The CMS hides the domain-management buttons on shared rows. `available_domains` is unchanged.
- Audit: actions on a group mailbox are recorded on the acting site with `owner_site_id` added. Group changes: `comail.share_group_changed` (`from`, `to`, `members`, `source`) on every site touched. The CMS module switch (`ComailSiteConfigurer`) also counts group domains, and a group change re-queues the configure push.
- Ops: `php artisan ops:comail-share makermach makermak` (slug, id or primary domain; joins the group one of them already has, else a new one; sites in two different groups are refused), `php artisan ops:comail-share --clear makermak` (a group left with one site is cleared too), `php artisan ops:comail-share` lists the groups. Site detail → CoMail card shows the group members; Super Admin (`ops.danger`) gets **Ortak posta grubu** (other site's slug or domain → **Gruba ekle**) and **Gruptan çıkar** (`POST /sites/{site}/comail/share-group`). Not exposed over MCP.

## Deploy

1. Deploy Plane; `php artisan migrate --force` (creates the tables and seeds the three packages).
2. `/mail-servers` → New: provider **CoMail (mailcow)**, base URL `https://mail.codron.co`, mail hostname `mail.codron.co`, the mailcow read-write API key (allowed only from 72.62.117.147) → **Bağlantıyı dene**.
3. Cloudflare: keep `mail_template_enabled` on (the CoMail check already skips the Hostinger rows while CoMail exists) or turn it off on accounts that should never get template mail rows.
4. New sites enroll by themselves. Existing ones: `php artisan ops:comail-enroll --all --dry-run`, then per site or `--all` (try deamon-test first).
5. The CMS needs the `comail` module (CMS PR) before the configure push succeeds; until then the hourly reconcile keeps retrying.
6. Shared mail group (after migrate): `php artisan ops:comail-share <site> <site>` only on the user's instruction.
7. Send limits: run `php artisan ops:comail-rate-limits` (dry run) once. Set `COMAIL_RATE_LIMITS_ENFORCED=true` and run `--apply` only on the user's instruction, one `--domain=` first.
8. v2 billing: Posta → Ödeme ayarları (iyzico keys, PayTR merchant id/key/salt, IBAN; start in sandbox/test mode), PayTR panel Bildirim URL = `https://<plane>/pay/callback/paytr`, package yearly prices; webmail SSO secret via `php artisan ops:comail-sso-secret` into the webmail plugin config.

## Tests

`tests/Feature/Comail/*` (API, DNS, enrollment, ops, H-Posta, billing API, checkout, expiry, billing ops, webmail SSO, webmail host, share group, welcome mail, site SMTP app password, Toplayıcı `ComailCollectorApiTest`, launch mailbox `ComailLaunchMailboxTest`, send limits `ComailRateLimitTest`) and `tests/Unit/Comail/*`. `Http::fake` only: `Support/FakeMailcow` (stateful mailcow), `Support/FakeCloudflare`, `Support/FakeDnsResolver`, `Support/FakeIyzico`, `Support/FakePaytr`.
