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
- `PUT` on a withdrawn listing publishes it again. `PUT` on a hidden one stores the version and it stays hidden.
- The flow of a hidden listing does not come back (`forbidden`), neither as a new listing nor as an update of another one. Every
  version of every hidden listing of the site counts. Flows are compared by `graph_hash` (`MarketFlow::fingerprint()`): the steps
  without names, ids, positions, order in the file and spacing. A flow that was really changed is a new flow.
- Only a published listing can be verified.

## Data

| Table | Holds |
|---|---|
| `automation_market_sites` | Per site: official flag, publish block, what the CMS accepted as the market address |
| `automation_market_listings` | The live texts, version number, install count, verify / hide / withdraw marks |
| `automation_market_versions` | Every version with its graph, never deleted or changed; `content_hash` covers everything, `graph_hash` the steps alone |
| `automation_market_installs` | One row per listing and site (the publisher's own copy is not counted) |
| `automation_market_reports` | Reports; a unique `open_key` allows one open report per site and listing |

**When a site is deleted.** Archiving changes nothing. Deleting for good (`forceDelete`) keeps listings whose live version is
verified, without an owner: an operator vouched for them and other sites use them. The rest is withdrawn, because nobody is
left to fix it. Copies on other sites belong to those sites and keep working in every case.

## Automatic check

All of it is pure and rejects, it never repairs. Official publishers go through the same check, except for claims of trust.

| Class | Looks at |
|---|---|
| `MarketSubmission` | The fields of the request |
| `MarketTextScanner` | One text. The CMS carries the same class as `AutomationMarketTextScanner` |
| `MarketTlds` | Every top-level domain (IANA, date in the file), same copy in the CMS |
| `MarketGraphChecker` | The shape of the graph, its texts and where its data goes |
| `MarketFlow` | Where a variable comes from; also used by the operator page |
| `MarketClaims` | Claims of trust in names and texts |

- **Texts:** e-mail addresses and any `@`, web addresses (with or without `http`, any real top-level domain), phone numbers, IBANs,
  key-like long strings, HTML tags, invisible and direction-changing characters, anything in `{{ }}` that is not a plain path. A
  text is also read after Unicode folding, percent and HTML entity decoding and joining of split letters. A text that cannot be
  read is refused.
- **Graph:** known step types, operators and branches, one start, no cycle, at most 50 steps, 100 edges, 64 KB, 12 levels. Each
  step type has a fixed list of fields (`MarketGraphChecker::FIELDS`); any other field, or one of the wrong type, is refused, and so
  is anything next to `cron` in a schedule. Every value and every array key is scanned; list items are also scanned joined together.
  A loop runs over variables only, never over a fixed list.
- **Pieces of an address:** a variable may not read back a fixed text that was typed into another step (`{{ steps.a1.message }}`
  when `a1` has a typed `message`), fields whose name ends in `url`, `link` or `href` take no `steps.*`, and single words typed into inputs are
  also read joined in running order. Outputs that echo an input under another name are listed in `MarketFlow::ECHOES`: **add new
  ones there** when a CMS action starts to do that.
- **Visitor data:** after a `forms.*` trigger, `trigger.*` (also through a step or a loop) may not fill ids, amounts, prices, status
  and the like. It may fill the recipient as long as the same step uses no data of other steps elsewhere.
- **Claims of trust:** the publisher name may not look like Deamon or CodRon and may not say official, verified or approved. Name
  and summary may not either, and may not carry ticks and shields. "Sipariş onaylanınca haber ver" is fine. Official publishers
  are exempt.

Field problems answer `validation_failed`, content problems `unsafe_content`. Reasons are Turkish and name the step, never the
text that was found.

Known costs and gaps, chosen on purpose:

- "Fiyat.Net tutar" passes, so "Ornek.Net" and "Ornek.Info" written with one capital letter pass too. With a path after them,
  in lower case or in capitals they are caught.
- A ten-digit number that starts like a mobile number ("Sipariş 5321234567") is refused as a phone number.
- Numbers written as words, and an account name without `@` ("instagramda ornek"), are not found.

`tests/Fixtures/automation-market-text-cases.json` lists texts that must pass and must be refused. The CMS has the same file and
the same scanner: change both repositories together.

## Site API

Prefix `/internal/site/v1/automation-market`, routes in `routes/internal-site-automation-market.php`. Order: ceiling per IP,
body size (64 KB for the whole request), signature (`EnsureSiteMailSignature`, same as CoMail), then 60 requests a minute per
site. No answer carries the publishing site's id, name or domain.

Limits per site: 50 listings that are not withdrawn, 10 publishes and updates in 24 hours, 20 reports in 24 hours. Writes of one
site run one after the other (row lock on `automation_market_sites`), so parallel requests cannot pass a limit together.
`GET /mine` answers `{"items": [...]}` with at most 200 listings, withdrawn ones last. `trigger` is `schedule` or `manual` for flows that start that way.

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

- After a `forms.*` trigger a red line marks each step whose recipient or value the visitor decides.
- A stored graph that cannot be read in full shows what can be read and a red note.
- Verify and show again carry the version the operator is looking at. When the publisher sent a newer one meanwhile, they are refused.
- Hide and block need a reason; the publisher reads the hide reason in its own panel.
- A blocked site cannot publish or update. It can browse, install and withdraw. Its listings stay unless the operator ticks
  "hide its current automations too". Unblocking does not bring hidden ones back.
- Turning the official flag off takes the badge from all listings at once, drops their verification, and hides those whose
  publisher name is ours or whose texts claim our approval.

Every change is in the audit log (`automation_market.*`). MCP tools: [mcp.md](mcp.md#automation-market).

## Tests

`tests/Unit/AutomationMarket` (scanner, graph), `tests/Feature/AutomationMarket` (site API, configure push, panel, MCP).
