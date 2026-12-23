# Search Console data for the sites (Deamon SEO+)

Plane holds the one Google Search Console connection of the fleet. A CMS site with the add-on **Deamon SEO+** (`seo-plus`) asks Plane for the search data of its own domain over the signed site API. No Google credential ever reaches a site.

This is not the verification tag and GA4 screen of a site: that is [search-integrations.md](search-integrations.md).

## Connection

Panel: **Search Console** (`/search-console`). Everybody signed in reads it; saving, connecting and disconnecting need `ops.danger` (Super Admin), because this account sees every customer's data.

`search_console_settings` has one row: `client_id`, `client_secret`, `refresh_token`, `access_token` (the last three encrypted at rest, hidden, never echoed), `access_token_expires_at`, `account_email`, `connected_at`, `broken_at`, `last_error`, `last_error_at`. The access token is kept in this row and not in the cache, so no token is stored in plain text.

- Authorization code flow with `access_type=offline` and `prompt=consent`. Scopes: `webmasters.readonly`, plus `openid email` to show the connected account. The callback refuses an answer without the Search Console scope or without a refresh token, and then keeps the old connection.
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

Success is `{"ok": true, ...}`, an error `{"ok": false, "error": code, "message": Turkish text}`:

| Status | Code | When |
|--------|------|------|
| 403 | `addon_required` | The site has a package without the module `seo-plus`. A package with every module has it; a site without an agreement is not limited |
| 409 | `not_connected` | No working Google connection |
| 404 | `property_missing` | No verified property covers the domain, or the domain is not proven to be this site's |
| 422 | `validation_failed` | Bad or unknown field, range above 490 days, end in the future, foreign URL, a query string |
| 429 | `rate_limited` | Quota of the site, daily inspections, or Google's quota |
| 502 | `google_error` | Google did not answer, or refused the call |

A wrong signature is 401 `unauthorized`, as on the other site APIs. `status` stays 200 when Google does not answer: `connected: true`, `property: null`, `reason: null`.

Equal questions are answered from the cache for an hour (site + connection + property + hosts + body), the list of properties for 10 minutes. Errors are not cached.

**Inspections** are limited per site and day (`module_limits` `seo-plus.inspections_daily`; missing = 10, `null` = unlimited). A cached answer and a call Google did not carry out cost nothing. The count is in the cache, so clearing the cache restarts it. `seo-plus.history_days` is the CMS's business.

## Which data belongs to a site

One domain property may cover the subdomains of several customers, so this is the part to be careful with.

1. **Host.** The primary domain of the site; when that is a platform host (`*.testdomain.tr`, `*.sitedemo.tr`, a generated Coolify host), its first customer domain. One host and its `www` twin, nothing else. A host that another site holds (an archived one too) gives nothing; a `www` twin that another site holds is left out.
2. **Proof.** A row in `site_domains` is only what somebody typed, and `verified_at` only says that Plane wrote it to Coolify. The host must therefore answer the agent's health call signed with **this site's own secret**, without a redirect. Another Deamon site, a parked page or a domain that forwards here cannot. A proof is kept for 24 hours, a missing one for 5 minutes.
3. **Property.** Only verified ones of our account, in this order: `sc-domain:host`; `https://host/` or `https://www.host/` (the CMS's canonical host first); `sc-domain:` of a parent domain. Never a public suffix.
4. **Filter.** Every query carries an anchored regular expression on `page` with exactly those hosts, totals included. Rows with a page and sitemaps are checked again before they leave Plane. An inspected URL must be on those hosts.

The site never names a property: an unknown body field or a query string is refused.

Limits to know:

- Data of further alias domains and subdomains of the same site is not returned.
- With a filter on `page`, Google counts by page and not by property, so totals can differ a little from the Search Console overview.
- With only an `https://host/` property the data of `www` is missing, because that property does not have it. A domain property is better.
- After a domain leaves a site, Plane stops at once when the row is gone. When only DNS moved away, the proof can live on for up to 24 hours.

## Files

- `app/Services/SearchConsole/`: `GoogleOAuth` (tokens), `SearchConsoleClient` (Google calls), `SiteSearchHosts` (host and proof), `SearchScope` (property, filter), `SearchConsoleInput` (validation), `SiteSearchConsole` (add-on, cache, daily limit)
- `app/Http/Controllers/Internal/SiteSearchConsoleController.php`, `routes/internal-site-search-console.php`
- `app/Http/Controllers/Ops/SearchConsoleSettingsController.php`, `routes/ops/search-console.php`, `resources/views/ops/search-console/edit.blade.php`
- `lang/{tr,en}/search_console.php`
- Tests: `tests/Feature/SearchConsole/*`
