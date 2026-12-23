# Mail-only customers

Customers who buy only e-mail: a `Site` of kind `mail` without a CMS, server application or theme.

## Plane screens

`/mail-customers` (Posta > Mail müşterileri; the command palette finds customers by name, slug and domain). Routes: `routes/ops/mail-customers.php`, controller `Ops\MailCustomerController`. The `{mailCustomer}` binding goes through `Site::mailOnly()`, archived customers included, so a Deamon site is 404 here and a mail customer is 404 under `/sites`.

**Roles.** Every role reads. Creating, package, opening, domains, DNS check and managers need `ops.write`. Closing, archiving, restoring, and in the panel deleting and opening a mailbox in webmail need `ops.danger` (Super Admin).

**List.** Reads stored values only and never calls mailcow. Views: *DNS eksik* (checked, with missing or different records), *Alanı dolan* (90 % of the package storage used), *Kapalı* (a domain off in mailcow, closed, or archived). Something never measured says "Ölçülmedi", never 0.

**Usage.** `sites.comail_mailbox_count`, `comail_used_bytes`, `comail_allocated_mb`, `comail_usage_at`. Written from the overview the page loads, after every successful write made from Plane, and hourly at :20. The round queues one `RefreshMailCustomerUsageJob` per customer, 3 seconds apart. When mailcow does not answer, the last measurement stays. What a manager changes on the customer screen shows up with the next round or when the customer page is opened.

**Creation** (`MailCustomerSetup`). Name, domain and package are required; no package is preselected. A domain mailcow already has is adopted as it is: a closed one stays closed, existing mailboxes are listed and never touched, and the package limits are written only when the package is saved on the customer page. First mailboxes are created without a known password: each gets a password link. The answer page lists what worked and what did not; `complete: false` means the customer exists but a mailbox or the invitation failed. The page is the answer to the POST, is not cached, and is the only place the links appear.

**Customer page.** The mail panel (`public/js/mail-panel.js`) with `/mail-customers/{id}/api` as its base. That is `routes/comail-endpoints.php` behind `StaffMailCustomerApi`, which checks the role, names the staff member for the audit and refuses billing writes. Beside it: state, package, domains with their DNS summary, managers. "Müşteri ekranını gör" only opens the customer host; there is no signing in as the customer.

**State** (`MailCustomerState`).

| State | `sites.status` | mailcow | Managers |
|---|---|---|---|
| Open | active | domains on | can sign in |
| Mail off | active | at least one domain off | can sign in |
| Closed | stopped | domains off | cannot sign in |
| Archived | stopped, soft-deleted | domains off | cannot sign in |

- Closing sets every domain inactive. Senders get a temporary error; nothing is deleted. If one domain cannot be closed the customer stays open and the answer names it.
- Opening refuses a domain without an active mailbox (`domain_without_mailboxes`): its mail would be rejected for good. Other domains still open and the answer names the refused one.
- Archiving needs a closed customer and only hides the row in Plane. The domain stays taken. Restoring brings the customer back closed.

**MCP.** `list_mail_customers`, `get_mail_customer`, `create_mail_customer`, `set_mail_customer_package`, `open_mail_customer`, `close_mail_customer`, `invite_mail_manager`: see [mcp.md](mcp.md#mail-only-customers). Archiving and restoring are panel only.

## Customer screen

`https://posta.codron.co` lets the customer's own people manage the mail: the CMS mail screen without a CMS. Routes: `routes/mail-portal.php`. The panel (`public/js/mail-panel.js`) talks to `/api/*`, which is `routes/comail-endpoints.php`, the same file the signed site API mounts. An endpoint added there appears in both; only `/smtp-*` is missing here.

**People.** One `mail_managers` row per e-mail address and one `mail_manager_accesses` row per customer that person manages. One person therefore has one password and one sign-in, and removing somebody from one customer leaves the others alone. Starred mailboxes are on the access row.

**Invitation.** 7 days, single use; a new invitation cancels the previous one. The address may be a mailbox of the customer itself (see **One password**). Somebody new chooses a password; somebody who already has an account confirms the existing one, so an invitation link alone never opens an account.

**One password.** A manager whose address is on an active CoMail domain signs in with the password of that mailbox, and accepts an invitation with it. Plane stores no password for them and asks the mail server instead (`MailboxPasswordCheck`: IMAP `AUTHENTICATE PLAIN` to the CoMail host on 993, certificate checked), so a password changed anywhere counts at once. Managers with an address elsewhere keep the password they chose here.

- Whoever knows the mailbox password can manage every mailbox of the customer. IMAP also accepts the mailbox's app passwords.
- mailcow bans an address for 30 minutes at the 10th failure, and forgets failures only after 10 minutes without any. Plane's address is also that of the customer sites on the same server. So `MailboxLoginBudget` lets all visitors together make 4 wrong attempts, 3 of them from networks nobody signed in from lately, and starts over only after 11 minutes without one. The mail server is asked only about somebody who may sign in.
- The price: somebody who knows a manager's address can hold back new sign-ins with a mailbox password, for all customers, as long as they keep guessing. Open sessions and known networks go on. If that happens, the way out is mailcow's allowlist for Plane's address, which also lifts the ban for the sites there. The page says when the attempts are used up, which tells a persistent visitor that the address is a manager; the alternative is a misleading answer to the owner.
- A session ends when the mailbox password changes, wherever that happened: `MailboxPasswordStamp` compares mailcow's `passwd_update` with the one at sign-in, at most a minute old, and at once for a change made through Plane or a CMS. While mailcow does not answer, sessions go on.
- "Şifremi unuttum" points to support for every address on a CoMail domain, account or not: a link would go to the mailbox nobody can open. Staff hand over a mailbox password link.
- An address on a CoMail domain without a mailbox cannot be invited (`mailbox_missing`).

**Forgotten password.** 1 hour, single use. The page answers the same for every address, and the lookup happens in a queued job, so timing does not tell either.

**Session.** Guard `mail`, never the staff guard. The cookie is `__Host-mail-portal` (this host only, whatever `SESSION_DOMAIN` says). `ResolveMailCustomer` checks on every request that the person is not disabled, the password has not changed since sign-in, and the chosen customer is still open and still theirs; otherwise the session ends. The customer always comes from the session, never from the request. Somebody with several customers picks one on `/musteri`.

**Limits.** Sign-in: 5 per 5 minutes for an e-mail + IP, 30 per 10 minutes for an IP, and 50 failures an hour for an e-mail from networks nobody signed in to it from in the last 30 days (a known network is exempt, so nobody can lock an owner out; an unknown address behaves the same). An IPv6 visitor counts by its /64 (`MailPortal::network()`). A forgotten password can be reset by somebody with an open customer or an open invitation to one; with only an invitation the new password is for accepting it. Reset mails: 3 an hour per address, 10 requests per 10 minutes for an IP. API: the per-customer limit of the signed API. Passwords chosen here are 12 to 72 characters. A refused sign-in always takes 2.5 seconds.

**Audit.** `MailActor` on the request names who acts. `AuditLog` stamps every row written during that request: `source: portal` with the manager, or `source: ops` with the staff user. Fields with those names in the request body are ignored.

**Checkout.** The card page stays on Plane's own host (`APP_URL`), and orders made here always return to `/paket`.

## Password link

`POST /mailboxes/{address}/password-link` returns a link with which the mailbox owner chooses the password, so nobody has to send one. It works for mail-only customers and for Deamon sites, and the page (`/sifre/{token}`) needs no sign-in.

- 24 hours, single use, one open link per mailbox: a new link cancels the old one. At most 10 per mailbox an hour.
- Only the hash of the token is stored. The url is returned once.
- Changing or deleting the mailbox, or creating it again, cancels its link.
- The token is claimed before mailcow is called and released when mailcow fails, so a failed attempt can be repeated.
- On use, the mailbox must still exist on a domain of that customer, and the customer must still be open.

Link tokens (password link, invitation, reset) are part of the path and so can appear in the proxy's access log. A used or expired one is worthless.

## Host

`OPS_MAIL_PORTAL_HOST` (default `posta.codron.co`) is the customer host. Going live needs the DNS record and the domain on Plane's Coolify application.

- On that host only the routes in `routes/mail-portal.php`, the static assets and `/up` answer; `/` goes to `/kutular`. Everything else in Plane is 404 there, including routes added later (`RestrictMailPortalHost`).
- The customer routes are bound to that host and are 404 on every other one. A forged `X-Forwarded-Host` opens neither side.
- The routes use their own middleware group `mail-portal`, not `web`, so the ops IP list does not apply to them.
- Pages allow no inline script or style, no framing and no caching, and are not indexed (`MailPortalHeaders`).
