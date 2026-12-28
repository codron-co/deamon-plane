# Deamon Plane — Dokümantasyon

## Başlangıç

- **[Subagent starter prompt](../.cursor/prompts/000_START-Plane-Orkestrasyon.md)** — yapıştır; orkestratör + dalgalar
- [Subagent orchestration (özet)](subagent-orchestration.md) · [.cursor/README.md](../.cursor/README.md)

## Ana plan

- **[Implementation plan](plans/2026-08-13-deamon-plane.md)** — fleet, Coolify, agent, tema mağazası, task checklist
- [Coolify spike notes (Dalga 0)](plans/2026-08-13-coolify-spike-notes.md) — API map; **Go**
- [Progress ledger](plans/progress-ledger.md)
- [Plane inceleme ve öneri raporu (2026-09-14)](plans/2026-09-14-plane-review-and-proposals.md) — envanter, boşluklar, otomasyon / özellik / güvenlik önerileri, öncelik dalgaları
- [Theme Git connections spec](superpowers/specs/2026-09-10-theme-git-connections-design.md) — one Plane GitHub App, many Themes installations (Settings paste retired)
- [Theme Git connections plan](plans/2026-09-10-theme-git-connections.md) — code-worker todos; CMS **1.2.7** git `repo` allowlist already landed in `deamon`
- [Site admin management spec](superpowers/specs/2026-09-11-site-admin-management-design.md) — HMAC CMS admins from site detail

## Referans

- [Architecture](architecture.md)
- [Decisions (ADR)](decisions/README.md) — [ADR-12](decisions/adr-12-site-config-from-plane.md): customer site env = 6 bootstrap keys; every other setting via signed agent → site DB; security baseline in CMS code; `APP_ENV` always `production` · [ADR-10](decisions/adr-10-health-app-filter-verdict.md): `health` / `app` filters are SQL over a persisted verdict · [ADR-11](decisions/adr-11-dom-test-harness.md): skip Playwright; `node --test tests/js/*.js` covers toolbar URL, poll backoff, bulk interpolate, `isTyping` / `confirmOpen`, `pageIsHidden` / `shouldSchedulePoll`, Settings `textMatches`, list `fetch` / `replaceState` (no jsdom — duck-typed `{ hidden: true }` and `{ origin, pathname }`)
- [Security](security.md)
- [Panel design shared with the CMS admin](ui/deamon-admin-ui.md) — synced tokens and shell, `plane-admin.css`, icons, appearance
- [Related infra (Mailcow vb.)](related-infra.md) — CoMail (shared mailcow) and Hostinger mail **in scope**
- [Domain redirects (301)](modules/domain-redirects.md) — extra hosts 301 to the primary via Plane-written Traefik labels
- [App instances](modules/app-instances.md) — own Coolify application or shared pool, the guard that keeps app-level work off an application more than one site uses, tenant record
- [Ops Sites CRUD](modules/ops-sites.md) — draft desired state + provision POST + channel switch
- [Site assistant](modules/site-assistant.md) — who may draft customer requests: per-site switch, stop for all, the 15-minute key of one request; the worker with its models, prices, monthly limit and measuring command
- [Bot Koruması](modules/bot-shield.md) — fleet switch of the CMS bot shield: one site or all, off / observe / on
- [Async list regions](modules/ops-list-async.md) — search / filter / sort / paging / column prefs without a page reload
- [Activity](modules/ops-activity.md) — jobs + deploys + audit rows; fleet history the widget is not
- [Mail servers](modules/mail-servers.md) — Hostinger token in Plane; CMS HMAC proxy
- [CoMail](modules/comail.md) — shared mailcow: packages, mail domains, DNS, CMS configure + site API
- [Site packages](modules/site-packages.md) — modules and limits per customer site, paid add-ons, agreement + discount, signed push to the CMS
- [Site orders](modules/site-orders.md) — self-service sites: signed order webhook, building without manual work, grace and suspension
- [Automation market](modules/automation-market.md) — automations sites share: publish check, badges, site API, operator review
- [Scraping credits](modules/scraper-credits.md) — per-site wallet, worker ledger API, site token push
- [Database servers](modules/database-servers.md) — shared MySQL for sites, SQL console, moving a site, watch list
- [Mail-only customers](modules/mail-customers.md) — customers without a Deamon site: Plane screens, customer host posta.codron.co, password links
- [Software mail](modules/platform-mail.md) — Deamon product SMTP + notification toggles (global + per-site)
- [Deployment (Coolify Compose)](modules/deployment.md)
- [Coolify HTTP adapter](modules/coolify-client.md) — N connections, allowlists, site dropdowns
- [Coolify deploy webhooks](modules/coolify-webhooks.md) — HMAC or query token + deployments UI + fleet KPI
- [Site agent client](modules/agent-client.md) — HMAC health poll + version gate + unhealthy KPI
- [MCP endpoint](modules/mcp.md) — `/mcp` for AI agents: bearer tokens (`ops:mcp-token`), write tools run the panel routes in-process (same validation, policies, audit)
- [Small screens](modules/ops-mobile.md) — tables as cards, scrolling tabs, menus and background tasks below 1024px
- [Deamon MCP gateway](modules/deamon-mcp-gateway.md) — one public MCP server (`https://mcp.codron.co/deamon/mcp`) for customers' ChatGPT: Plane OAuth server + OAuth client of each site, stateless proxy to `/mcp/admin`
- [Site admins](modules/site-admins.md) — CMS admin list/create/reset/deactivate/delete via agent
- [Arama & Analitik](modules/search-integrations.md) — per-site Search Console / Bing / Yandex verification + GA4 / GTM / Metrica / Clarity pushed over the agent; fleet column + filter; operator steps
- [Search Console data](modules/search-console.md) — Plane's one Google connection and the signed API that gives each site with Deamon SEO+ its own search data
- [SEO Pro](modules/seo-pro.md) — paid measurements (ranks, maps, backlinks, keywords, AI answers, page speed) with Plane's provider keys, credits per site and a daily spend cap
- [Push gateway](modules/push-gateway.md) — mobile app record of each site, the central Apple / Google push keys and the signed API the sites send notifications through
- [Instagram live check](modules/instagram-live.md) — Facebook Login per site and the signed API that tells a site whether its Instagram account is live
- [Theme catalog](modules/theme-catalog.md) — Git connections under Themes (Manifest + all/selected; no ZIP)
- [Theme agent client](modules/theme-agent-client.md) — assign via CMS `X-Deamon-*` HMAC
- [GitHub theme webhooks](modules/github-webhooks.md) — distinct from Coolify deploy webhooks
- [CI-gated rollout](modules/ci-gated-rollout.md) — `workflow_run` gate: CMS fleet rollouts (canary → fan-out, halt / resume) and theme `ci_gate`; CI gate mode (Settings → CI kapısı: wait / bypass / pause when GitHub CI is off)
- [Cloudflare HTTP adapter](modules/cloudflare-client.md) — token, parent-zone A attach, preview wildcard, DNS template
- [Site detail UI reference](prototypes/site-detail-reference.html) — golden Site detail layout; identity mark loads the live domain favicon
- [Runbooks](runbooks/README.md) — deploy-plane / provision / import / channel-switch / agent-secret-inject / theme-rollout / token-rotation
- [CI and CI-gated deploy](runbooks/ci-cd-plane.md) — GitHub Actions `CI` (pint, Larastan, sqlite + MySQL tests, node, image boot), `composer check`, Coolify deploys Plane only when CI is green

## Sınır

| Bu repo | Deamon CMS (`codron-co/deamon`) |
|---------|----------------------------------|
| Ops panel, Coolify orkestrasyon, tema katalog state, Hostinger mail proxy | Tek-site CMS, site agent endpoint’leri |
| Multi-tenant SaaS değil | Multi-tenant SaaS değil |
| Subagent build: `.cursor/prompts/` | Agent Task 8/11 ayrı track |
