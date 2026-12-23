# Mail-only customers

Customers who buy only e-mail: a `Site` of kind `mail` without a CMS, server application or theme.

## Customer screen

`https://posta.codron.co` lets the customer's own people manage the mail: the CMS mail screen without a CMS. Routes: `routes/mail-portal.php`. The panel (`public/js/mail-panel.js`) talks to `/api/*`, which is `routes/comail-endpoints.php`, the same file the signed site API mounts. An endpoint added there appears in both; only `/smtp-*` is missing here.

**People.** One `mail_managers` row per e-mail address and one `mail_manager_accesses` row per customer that person manages. One person therefore has one password and one sign-in, and removing somebody from one customer leaves the others alone. Starred mailboxes are on the access row.

**Invitation.** 7 days, single use; a new invitation cancels the previous one. An address inside a domain managed for that customer is refused, because a lost mailbox would lock the person out. Somebody new chooses a password; somebody who already has an account confirms the existing one, so an invitation link alone never opens an account.

**Forgotten password.** 1 hour, single use. The page answers the same for every address, and the lookup happens in a queued job, so timing does not tell either.

**Session.** Guard `mail`, never the staff guard. The cookie is `__Host-mail-portal` (this host only, whatever `SESSION_DOMAIN` says). `ResolveMailCustomer` checks on every request that the person is not disabled, the password has not changed since sign-in, and the chosen customer is still open and still theirs; otherwise the session ends. The customer always comes from the session, never from the request. Somebody with several customers picks one on `/musteri`.

**Limits.** Sign-in: 5 per 5 minutes for an e-mail + IP, 30 per 10 minutes for an IP. Reset mails: 3 an hour per address, 10 requests per 10 minutes for an IP. API: the per-customer limit of the signed API. Passwords are 12 to 72 characters.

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
