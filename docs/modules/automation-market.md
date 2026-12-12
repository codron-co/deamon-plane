# Automation market

Customer sites publish their automations here, see each other's and install copies. Operators check them in Plane.
Decision of 12.12.2026: this market is in scope, it is free, and it carries flow definitions only (no code, no files).

The contract between the CMS and Plane (endpoints, fields, error codes) is `docs/modules/automation-market.md` in the CMS
repository. This page is the Plane side.

## Badges and states

| Badge | When |
|---|---|
| `official` | The publishing site has the official publisher flag |
| `verified` | An operator verified exactly the version that is live now |
| `community` | Everything else that passed the automatic check; visible at once, shown as "Doğrulanmadı" |

Badge and state are never stored, they are read from the facts (`AutomationMarketListing::badge()`, `status()`):
hidden by an operator beats withdrawn by the publisher beats published.

- An update makes a new version; `verified_version` stays behind, so the badge drops by itself.
- Same content sent again makes no new version. The same `POST` again answers with the listing it already made (200, not 201).
- `PUT` on a withdrawn listing publishes it again. `PUT` on a hidden one stores the version and it stays hidden; sending the
  hidden flow as a new listing is refused (`forbidden`).

## Data

| Table | Holds |
|---|---|
| `automation_market_sites` | Per site: official flag, publish block, what the CMS accepted as the market address |
| `automation_market_listings` | The live texts, version number, install count, verify / hide / withdraw marks |
| `automation_market_versions` | Every version with its graph, never deleted or changed |
| `automation_market_installs` | One row per listing and site (the publisher's own copy is not counted) |
| `automation_market_reports` | Reports; a unique `open_key` allows one open report per site and listing |

**When a site is deleted.** Archiving changes nothing. Deleting for good (`forceDelete`) keeps listings whose live version is
verified, without an owner: an operator vouched for them and other sites use them. The rest is withdrawn, because nobody is
left to fix it. Copies on other sites belong to those sites and keep working in every case.

## Automatic check

`MarketSubmission` reads the fields, `MarketGraphChecker` the graph, `MarketTextScanner` every single text. All three are pure
and reject, they never repair. Official publishers go through the same check.

- Texts: e-mail addresses and any `@`, web addresses (with or without `http`), phone numbers, IBANs, key-like long strings,
  HTML tags, invisible and direction-changing characters, anything in `{{ }}` that is not a plain path. A text is also read
  after Unicode folding, percent and HTML entity decoding and joining of split letters. A text that cannot be read is refused.
- Graph: known node types, operators and branches, one start, no cycle, at most 50 steps, 100 edges, 64 KB, 12 levels. Every
  value **and every array key** is scanned, unknown fields included; list items are also scanned joined together.
- The publisher name may not look like Deamon or CodRon unless the site is an official publisher.

Field problems answer `validation_failed`, content problems `unsafe_content`. Reasons are Turkish and name the step, never the
text that was found. Known cost: a four-part number such as `1.2.3.4` reads as an IP address and is refused.

## Site API

Prefix `/internal/site/v1/automation-market`, routes in `routes/internal-site-automation-market.php`. Order: ceiling per IP,
body size (64 KB for the whole request), signature (`EnsureSiteMailSignature`, same as CoMail), then 60 requests a minute per
site. No answer carries the publishing site's id, name or domain.

Limits per site: 50 listings that are not withdrawn, 10 publishes and updates in 24 hours, 20 reports in 24 hours. Writes of one
site run one after the other (row lock on `automation_market_sites`), so parallel requests cannot pass a limit together.
`GET /mine` answers `{"items": [...]}`. `trigger` is `schedule` or `manual` for flows that start that way.

## Telling the CMS where the market is

`AutomationMarketConfigurer` pushes `{schema, enabled, plane_base_url, plane_site_id}`, signed, to
`POST /internal/control/v1/automation-market/configure`, and remembers the hash of what was accepted.

- After every finished deploy, when the site does not hold the current address (`SiteSettingsAfterDeploy`).
- Hourly, at the end of `ReconcileSiteEntitlementsJob` (no new schedule): at most `ops.automation_market.configure_per_hour`
  (10) sites, one after the other, only those that miss it.
- A CMS without the endpoint answers a JSON 404: `unsupported`, not an error. Tried again after its next deploy or a week later.

`OPS_AUTOMATION_MARKET_ENABLED=false` tells every site to close the market, at the same pace. The site API itself keeps answering.

## Panel and MCP

**Otomasyon Pazarı** (`/automation-market`): listings with search, badge, state and open reports. A listing shows its steps in running order,
what it sends or changes and where, which data it reads, every text, versions and reports. An action key Plane does not know is
marked; add it to `lang/*/automation_market.php` (`keys`) and, when it sends mail, to `MarketGraphReader::MAIL_ACTIONS`.

| Action | Who |
|---|---|
| Read | Every operator |
| Verify, hide, show again, close a report, block a site | `ops.write` |
| Official publisher flag | Super Admin |

- Verify and show again carry the version the operator is looking at. When the publisher sent a newer one meanwhile, they are refused.
- Hide and block need a reason; the publisher reads the hide reason in its own panel.
- A blocked site cannot publish or update. It can browse, install and withdraw. Its listings stay unless the operator ticks
  "hide its current automations too". Unblocking does not bring hidden ones back.
- Turning the official flag off takes the badge from all listings at once, drops their verification, and hides those whose
  publisher name is ours.

Every change is in the audit log (`automation_market.*`). MCP tools: [mcp.md](mcp.md#automation-market).

## Tests

`tests/Unit/AutomationMarket` (scanner, graph), `tests/Feature/AutomationMarket` (site API, configure push, panel, MCP).
