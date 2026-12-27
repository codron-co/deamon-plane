# Search Console data for the sites (Deamon SEO+)

Plane holds the one Google Search Console connection of the fleet. A CMS site with the add-on **Deamon SEO+** (`seo-plus`) asks Plane for the search data of its own domain over the signed site API. No Google credential ever reaches a site.

This is not the verification tag and GA4 screen of a site: that is [search-integrations.md](search-integrations.md).

## Connection

Panel: **Search Console** (`/search-console`). Everybody signed in reads it; saving, connecting and disconnecting need `ops.danger` (Super Admin), because this account sees every customer's data.

`search_console_settings` has one row: `client_id`, `client_secret`, `refresh_token`, `access_token` (the last three encrypted at rest, hidden, never echoed), `access_token_expires_at`, `account_email`, `connected_at`, `broken_at`, `last_error`, `last_error_at`. The access token is kept in this row and not in the cache, so no token is stored in plain text.

- Authorization code flow with `access_type=offline` and `prompt=consent`. Scopes: `webmasters` (read, and submit sitemaps), plus `openid email` to show the connected account. The callback refuses an answer without the Search Console scope or without a refresh token, and then keeps the old connection.
- A connection made before 27 December 2026 has `webmasters.readonly`. It keeps reading, but Google refuses a sitemap submission: the site gets `write_not_allowed`, the connection is not marked as faulty and the screen asks for **Yeniden bağlan** once. Google is then not asked again for 7 days or until somebody reconnects.
- `state` is random, bound to the session and the user, valid for 10 minutes and used once, also when the answer is wrong.
- Another client ID drops the connection: a refresh token only works with the client it was given to. A blank secret keeps the stored one.
- Disconnecting revokes the token at Google (best effort) and forgets the account.
- `invalid_grant`, `invalid_client` and `unauthorized_client` mark the connection as **broken**: the screen shows it, the sites get `not_connected` and Google is not asked again until somebody connects (or saves a new secret for the last two). Other faults only fill **Son hata**, which the next good call clears.

Audit: `search_console.settings_updated`, `.connected`, `.connect_failed`, `.disconnected`, `.connection_failed`. Never a secret, token or code.

### Setting it up

1. Google Cloud: a project with the **Google Search Console API** turned on.
2. OAuth consent screen: publish it (**In production**). In "Testing" Google ends every refresh token after 7 days.
3. Credentials: OAuth client of type **Web application**, authorised redirect URI = the address on the Plane screen.
4. Plane: save client ID and secret, press **Google ile bağlan**, sign in with the account that owns the properties and tick the Search Console permission.

### Offering the add-on

The migration adds **Deamon SEO+** for 490 TRY a month or 4,900 TRY a year, VAT excluded, as an **internal** add-on: staff can give it to a site, the sites do not see it on their package screen. When the CMS module is live and the Google account is connected, a Super Admin opens **Site paketleri → Eklentiler → Deamon SEO+**, turns **Sitelerde gizli** off and saves (MCP: `update_site_addon` with `is_internal: false`). Prices are changed in the same form. The migration never touches a row that is already there.

## Site API

Prefix `/internal/site/v1/search-console`, same signature and order as the package requests: IP ceiling, body limit (64 KB), signature, 60 calls a minute per site.

| Call | Body | Answer |
|------|------|--------|
| `GET status` | none | `connected`, `property`, `host`, `reason` (null, `not_connected`, `property_missing`) |
| `POST query` | `start_date`, `end_date`, `dimensions` (0 to 3 of `date`, `query`, `page`, `device`, `country`), `row_limit` (1 to 5000, default 1000), `start_row` (default 0) | `rows`: `keys`, `clicks`, `impressions`, `ctr` (0 to 1), `position` |
| `POST inspect` | `url` (https, own host) | `result`: `verdict`, `coverage_state`, `robots_txt_state`, `indexing_state`, `page_fetch_state`, `google_canonical`, `user_canonical`, `last_crawl_time` |
| `GET sitemaps` | none | `sitemaps`: `path`, `last_submitted`, `last_downloaded`, `is_pending`, `errors`, `warnings` |
| `POST sitemaps` | `url`: exactly `https://{own host}/sitemap.xml` | `submitted: true`. Submits the sitemap to Google again |

Success is `{"ok": true, ...}`, an error `{"ok": false, "error": code, "message": Turkish text}`:

| Status | Code | When |
|--------|------|------|
| 403 | `addon_required` | The site has a package without the module `seo-plus`. A package with every module has it; a site without an agreement is not limited |
| 409 | `not_connected` | No working Google connection |
| 409 | `write_not_allowed` | `POST sitemaps`: Google was connected for reading only |
| 404 | `property_missing` | No verified property covers the domain, or the domain is not proven to be this site's |
| 422 | `validation_failed` | Bad or unknown field, range above 490 days, end in the future, foreign URL, a query string |
| 429 | `rate_limited` | Quota of the site, daily inspections, or Google's quota |
| 502 | `google_error` | Google did not answer or refused the call, or the site's host could not be checked just now |

A wrong signature is 401 `unauthorized`, as on the other site APIs. `status` stays 200 when Google or the site's host does not answer: `connected: true`, `property: null`, `reason: null`.

Equal questions are answered from the cache for an hour (site + connection + property + hosts + body), the list of properties for 10 minutes. Errors are not cached.

**Inspections** are limited per site and day (`module_limits` `seo-plus.inspections_daily`; missing = 10, `null` = unlimited). A cached answer and a call Google did not carry out cost nothing. The count is in the cache, so clearing the cache restarts it. `seo-plus.history_days` is the CMS's business.

**Sitemap submissions** come from the CMS about 10 minutes after the last publish, at most 6 a day. Plane stops a site at 12 a day (`rate_limited`); a call Google did not carry out costs nothing. A submission drops the cached `GET sitemaps` answer of the site.

## Which data belongs to a site

One domain property may cover the subdomains of several customers, so this is the part to be careful with.

1. **Host.** The primary domain of the site; when that is a platform host (`*.testdomain.tr`, `*.sitedemo.tr`, a generated Coolify host), its first customer domain. One host and its `www` twin, nothing else. A host that another site holds (an archived one too) gives nothing; a `www` twin that another site holds is left out.
2. **Proof.** A row in `site_domains` is only what somebody typed, and `verified_at` only says that Plane wrote it to Coolify. The host itself must therefore prove that it holds **this site's agent secret** (see [Host proof](#host-proof)). Another Deamon site, a parked page or a domain that forwards here cannot.
3. **Property.** Only verified ones of our account, in this order: `sc-domain:host`; `https://host/` or `https://www.host/` (the CMS's canonical host first); `sc-domain:` of a parent domain. Never a public suffix.
4. **Filter.** Every query carries an anchored regular expression on `page` with exactly those hosts, totals included. Rows with a page and sitemaps are checked again before they leave Plane. An inspected URL must be on those hosts.

The site never names a property: an unknown body field or a query string is refused.

### Host proof

`GET https://{host}/.well-known/deamon-host-proof?challenge={64 lowercase hex, random}`. The CMS answers 200 `{"proof": "<hex>"}` with `hash_hmac('sha256', 'deamon-host-proof|{host}|{challenge}', agent secret)`; host in lowercase without a port. The host may be a stranger's, so Plane sends no signature, site id or other secret, follows no redirect, waits 4 seconds at most and reads at most about 4 KB. One of host and `www` twin is enough.

| Outcome | When | Effect |
|---------|------|--------|
| proven | Valid proof | Data flows. Asked again after 24 hours |
| refused | Any other 2xx, 3xx or 4xx answer, or the name does not exist in DNS | An earlier proof is dropped at once, `property_missing`; kept for 5 minutes |
| unknown | Timeout, connection or certificate error, 429, 5xx, or Plane's own resolver is down | The last proof counts for up to 7 days. Without one: `google_error` with its own message, kept for 20 seconds, and `status` says `connected: true`, `property: null`, `reason: null` |

`RefreshSearchHostProofsJob` (hourly) queues `CheckSiteSearchHostJob`, 10 seconds apart, for live sites whose agreement has `seo-plus` and whose proof is missing or older than 20 hours, only while Google is connected. So requests normally find a fresh proof. The proofs are in the cache; clearing it only means one new check.

Limits to know:

- Data of further alias domains and subdomains of the same site is not returned.
- With a filter on `page`, Google counts by page and not by property, so totals can differ a little from the Search Console overview.
- With only an `https://host/` property the data of `www` is missing, because that property does not have it. A domain property is better.
- After a domain leaves a site, Plane stops at once when the row is gone. When only DNS moved away, the proof ends with the next check, within 24 hours; when the new address cannot be asked at all, after 7 days at the latest.

## Files

- `app/Services/SearchConsole/`: `GoogleOAuth` (tokens), `SearchConsoleClient` (Google calls), `SiteSearchHosts` (host, kept proofs), `HostProofProbe` (asks the host), `SearchScope` (property, filter), `SearchConsoleInput` (validation), `SiteSearchConsole` (add-on, cache, daily limit)
- `app/Http/Controllers/Internal/SiteSearchConsoleController.php`, `routes/internal-site-search-console.php`
- `app/Http/Controllers/Ops/SearchConsoleSettingsController.php`, `routes/ops/search-console.php`, `resources/views/ops/search-console/edit.blade.php`
- `app/Jobs/RefreshSearchHostProofsJob.php`, `app/Jobs/CheckSiteSearchHostJob.php`
- `lang/{tr,en}/search_console.php`
- Tests: `tests/Feature/SearchConsole/*`
