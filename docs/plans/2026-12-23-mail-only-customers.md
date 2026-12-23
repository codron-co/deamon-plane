# Mail-only customers

Status: approved by Emin (panel, 2026-12-23), with two changes that win over anything older below:

- The customer's manager may add and delete mailboxes, within the package limits.
- A customer with a Deamon site manages mail in the CMS (E-posta module); one without it uses `posta.codron.co`. Both offer the same features, one to one. So the customer screen also has bulk actions, autoreply, spam filter, quarantine, DMARC, aliases, catch-all and outgoing copies, domains and DNS, IMAP migration, package orders and webmail login, and the CMS gets the password reset link.

Plan: [2026-12-23-mail-only-customers-plan.md](2026-12-23-mail-only-customers-plan.md).

## Why

Some customers only want corporate mail on their own domain. They must show up in Plane, but must not cost a Coolify app, container, database or theme. First one: ceyizyolu.com (being set up on CoMail by hand; on 2026-12-23 the mailcow domain exists but is inactive and has no mailboxes yet).

## Goals

- A customer record with a domain, a CoMail domain, mailboxes and a mail package. Nothing is created in Coolify.
- Operators manage mailboxes, quota, forwards, catch-all and DNS from Plane.
- The customer's own manager gets a small screen: mailbox list, password reset link, quota.
- A CoMail domain set up by hand is adopted with its mailboxes; nothing is deleted.

## Not in this version

- Turning a mail-only customer into a Deamon site (the record stays compatible with it).
- Site SMTP credentials on the customer screen: they exist for a site's own SMTP settings.
- New packages or prices: they stay the Super Admin's decision. A customer cannot be created silently on the default package. Orders use the existing billing with the prices set there; a package without a price cannot be bought.

## Approaches

1. **Same `sites` table with `kind` = `cms` | `mail` (chosen).** Every CoMail service, `site_comail_domains`, `mail_orders` and `mail_subscriptions` already hang on `site_id`, so they work unchanged. Risk: about 150 `Site::query()` calls assume a CMS site.
2. Separate `mail_customers` table. Clean lists, but some 20 CoMail/billing services and four tables would need a second owner type.
3. A draft site without a Coolify app. No code, but it shows as a broken site everywhere and still has no customer screen.

The risk of 1 is met by making the safe side the default: `Site` gets a global scope `kind = cms`, so health checks, reconcile jobs, bulk actions, rollouts, KPIs and MCP site tools never see a mail customer. Mail code opts in through `Site::withMailOnly()`. Uniqueness checks (slug, domain) and `SiteComailDomain::site()` must see both kinds.

## Plane screens

- **Posta → Mail müşterileri** (`/mail-customers`): list with package, mailboxes, storage, DNS; search and segments update in place.
- **New**: name, domain, package (required, no preselection), optional first mailboxes, optional manager e-mail.
- **Detail**: mailboxes (add, reset link, quota, activate/deactivate, delete), forwards and catch-all, package, DNS (check, apply, move MX), manager (invite, revoke). Deletes ask first and need `ops.danger`.
- Existing pages keep listing their data; the badge "Yalnız mail" marks these customers there.

## Customer screen

- Separate host (proposal: `posta.codron.co`) served by Plane, restricted like `RestrictGatewayHost`: only the customer routes exist there, and the staff panel answers 404. These routes are outside the ops IP allowlist.
- Own guard and table (`mail_managers`), never the staff `users` table or roles. Every query goes through the manager's own customer.
- Sign-in: invitation link → own password. Reset by e-mail. The manager may use a mailbox on the managed domain (decided 23.12.2026); they sign in with that mailbox's password, and if it is lost staff hand over a password link from Plane.
- Rate limits on login, reset and link pages; audit rows for every change.

## Password reset link

- Random token, only its hash stored; single use, 24 hours, one live link per mailbox.
- Opening the page changes nothing (link previews); only the form submit does.
- The user sets the password; neither the manager nor Plane shows, stores or logs it.

## Adopting an existing mailcow domain

- Keep its state. `ComailDomainProvisioner::ensure()` sends `active: 1` on an existing domain today; adoption must not. An inactive domain answers senders with a temporary error, an active one without mailboxes rejects their mail for good. Activation is a separate, explicit step that is refused while the domain has no mailbox.
- Keep its DKIM key and selector: read them from mailcow (ceyizyolu.com uses `cm2`, not `dkim`), never add a key, and check the DNS record of that selector. An old `dkim._domainkey` record must not count as correct.
- Keep a send limit set by hand (existing `ComailRateLimits` rule).
- Mailcow limits above the chosen package stay as they are until the operator applies the package.

## Quota

Limits are the existing `ComailLimits` checks: per-mailbox maximum and package total.

## Tests

Feature tests with `FakeMailcow` / `FakeCloudflare`: no Coolify or agent call for a mail customer, every scheduled job skips it, adoption keeps mailboxes, tenant isolation, token reuse/expiry, limits, host restriction. The full existing suite must stay green. Screens checked at 1440 and 390.
