# Scraping credits (İşletme tarama)

Plane keeps the per-site credit wallet for the CMS `scraping` module (Google Maps business scan). The scan itself runs in the
separate **deamon-scraper** worker; the CMS cannot change its balance. Contract (binding): deamon `docs/modules/scraping.md`.

## Wallet and buckets

| Bucket | Size | Lifetime |
|---|---|---|
| Free | 100 credits **and** at most 50 businesses / month (every site, any package) | period |
| Package | free 0 · starter 10.000 · growth 30.000 · pro 100.000 credits / month | period |
| Add-on pack | 5.000 credits (or a manual grant) | 90 days (configurable per grant) |

- Consumption order: **free → package → packs (soonest-expiring first)**. The free place cap is proportional: 50 businesses with
  contact (2 credits each) = 100 credits.
- Nothing rolls over. A period is one calendar month anchored to the wallet's own start (`period_start` / `period_end`).
- Prices (TRY, VAT excluded) live in `config/scraper.php` and are display / invoicing only; Plane takes no payment here.
- Tables: `scraper_wallets` (one per site), `scraper_credit_packs`, `scraper_reservations`, `scraper_ledger_entries`
  (append-only: `grant | reserve | settle | late_settle | release | purchase | expire | adjust`, signed `credits` / `places`, `run_ref`,
  `reservation_id`, `meta`, `actor` = `worker | system | user:<id>`).
- Service: `App\Services\Scraper\ScraperLedger`. Every balance change runs in a transaction on the locked wallet row.

## Worker API (`/api/scraper`)

`Authorization: Bearer <SCRAPER_SERVICE_TOKEN>` (constant-time compare; no token configured = 404). Throttle `scraper-api`
(`SCRAPER_API_PER_MINUTE`, default 600/min per IP). No session, CSRF or ops IP allowlist.

| Endpoint | Body | Answer |
|---|---|---|
| `POST /reserve` | `{site, run_ref, credits, places}` | `{ok, reservation_id}` · 402 `{error: insufficient_credits, balance}` · 409 `run_already_reserved` |
| `POST /settle` | `{reservation_id, credits, places}` | `{ok, status: settled|late_settled, refunded, charged, shortfall}` · 409 `reservation_closed` (released by the worker) |
| `POST /release` | `{reservation_id}` | `{ok, refunded}` (closed reservation: `refunded: 0`) |
| `GET /balance?site=` | – | `{package, period_end, credits_left, free:{credits_left, places_left}, package_credits_left, pack_credits_left}` |

- `site` is the site slug. `credits_left` is everything usable now (free + package + packs).
- Reserve is all-or-nothing. A second reserve for the same open `run_ref` with the same amounts returns the same reservation.
- Settle charges at most the reserved amount (a higher report is capped and noted in `meta.over_reported`), refunds the rest
  last-consumed first; settling again answers the first result.
- Settle on a reservation the stale sweep already refunded (status `expired`) is not refused: the used amount (capped at the
  reservation) is charged again from the current buckets in consumption order (`late_settle` row, reservation status
  `late_settled`, answer `status: late_settled`, `refunded: 0`). The wallet never goes negative: what cannot be covered is kept
  as `shortfall` (answer, reservation column and `meta.shortfall`) for invoicing. Settling again returns the same answer and
  charges nothing. Only a reservation the worker released itself answers 409 `reservation_closed`.
- A refund after a period renewal does not refill the new period's free / package buckets (`meta.forfeited`); expired packs are
  not refilled either. The free buckets have their own period key (`free_period_start`, moved only by the monthly renewal), so a
  package change (`set_scraper_package`, which restarts `period_start`) forfeits only the old package credits of an open
  reservation; its free credits / businesses are still refunded.

## Schedule

- `scraper:renew-periods` hourly (`:15`, withoutOverlapping): renews ended periods (leftovers → `expire`, refill → `grant`),
  zeroes expired packs. Wallets also renew lazily on every worker call.
- `scraper:release-stale` every 15 minutes (withoutOverlapping): reservations open longer than `SCRAPER_RESERVATION_TTL_HOURS`
  (default 24) are refunded (`release`, `meta.reason = stale`, status `expired`); a later settle charges them again (`late_settle`).

## Site token and CMS push

- Site token = `hex(HMAC-SHA256(SCRAPER_SHARED_SECRET, site_slug))` (`ScraperSiteToken`). Never logged, rendered, audited or
  returned by MCP. A slug change changes the token: push again.
- `POST /internal/control/v1/scraping {enabled: true, worker_url, site_token}` over the signed agent (`ScraperSettingsAgent`,
  same signing / retry as the Turnstile push). A response that echoes the token counts as failure (`secret_echoed`).
- Sent automatically when `set_site_module` turns `scraping` on (`PushScraperSettingsJob`), or by hand ("Scraping ayarını it").
  Push state is kept on the wallet (`settings_pushed_at`, `settings_push_error`).

## Panel and MCP

Site detail → Infrastructure → **İşletme tarama (Scraping)**: package, usable credits, free allowance, packs, push state, add-on
pack (reason required), last 10 movements. Package changes and credit grants / deductions are **Super Admin only**
(`SitePolicy::manageScraperCredits`; the controls are hidden for others); operators view the wallet and push the settings.
Writes are audited
(`scraper.package_changed`, `scraper.pack_added`, `scraper.credits_granted`, `scraper.credits_deducted`, `scraper.settings_pushed`).

| Tool | Ability | Route |
|---|---|---|
| `get_scraper_wallet` | read | `ops.sites.scraper.show` |
| `set_scraper_package` (`package`, `restart_period`, `reason`) | write (Super Admin) | `ops.sites.scraper.package` |
| `grant_scraper_credits` (`kind: pack|grant|deduct`, `credits`, `days`, `reason` required) | write (Super Admin) | `ops.sites.scraper.credits` |
| `push_scraper_settings` | write | `ops.sites.scraper.push` |

`set_scraper_package` starts a new period now with the full package credits (old package credits expire); the free buckets are
not reset. The same package again is a no-op unless `restart_period` is true (paid renewal).

## Env (names only)

`SCRAPER_SHARED_SECRET`, `SCRAPER_WORKER_URL`, `SCRAPER_SERVICE_TOKEN`, optional `SCRAPER_RESERVATION_TTL_HOURS`,
`SCRAPER_API_PER_MINUTE`. These are Plane env, not site env (ADR-12 unaffected).
