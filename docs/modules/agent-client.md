# Site agent client

Task 9. Plane polls each Deamon CMS instance over a signed HTTP agent. CMS routes live in `codron-co/deamon` (health, themes **v1.2.7+**, admins **v1.2.13+**, site publish status **v1.2.16+**). Do not copy CMS middleware here. CMS SoT: `docs/modules/control-plane-agent.md` in the Deamon repo. Theme POSTs: [theme-agent-client.md](theme-agent-client.md). Admin mutations: [site-admins.md](site-admins.md). Module catalog (list / toggle CMS modules): [site-modules.md](site-modules.md).

## Endpoint (CMS)

`GET {agent_base_url}/internal/control/v1/health`

Expected JSON (no secrets):

| Field | Notes |
|-------|--------|
| `deamon_version` | Semver used by the channel version gate |
| `channel_hint` | Optional |
| `active_theme_id` | Optional |
| `php` | Optional |
| `queue_ok` | `false` counts as fleet **unhealthy** |
| `site_name` | CMS display name (CMS 1.2.27+). Compared with Plane's `sites.name`; a mismatch triggers `SiteIdentityPusher`. |
| `site_status` | CMS publish state (`draft` \| `published`). Absent on CMS < 1.2.x. Mirrored onto `sites.cms_site_status` |
| `search_integrations` | CMS 1.2.49+. `{module_enabled, google_verification, measurement, managed_at}` — shown on the site's **Arama & Analitik** tab as "Site bildiriyor". See [search-integrations.md](search-integrations.md). |
| `entitlements` | `{mode, revision, package}` of the package the CMS holds. A different revision triggers a push. See [site-packages.md](site-packages.md). |
| `usage` | Pages, languages, products, products on sale, blog posts, forms, admins, storage (MB); shown against the limits on the Package card. |
| `core_theme.in_sync` | CMS 1.2.30+. Stored as `core_theme_in_sync`. `false` = `themes/default` on the volume is older than the image seed (core:: views may 500). App health shows `core_theme_stale` (**Yeniden başlat**) and `CoreThemeHealer` restarts the app through Coolify once per `ops.agent.core_theme_restart_window_hours` (default 6); the entrypoint then refreshes the copy. Audit `site.core_theme_restarted` / `site.core_theme_restart_failed`. Off: `OPS_CORE_THEME_AUTO_RESTART=false`. |
| `theme_data` | `{mounted, writable, package}`: is `storage/app/theme-data` a volume, can php-fpm write to it, where is the active theme's data package (`installed`, `git`, `theme`, `missing`). Its presence marks an image that owns the volume; `ops:theme-data-volume` adds the volume only then. See [theme-data-volume.md](../runbooks/theme-data-volume.md). |

`sites.agent_base_url` is preferred. If empty, Plane uses `https://{primary_domain}`.

## HMAC (locked to CMS Task 8)

Canonical string: `{timestamp}.{nonce}.{rawBody}` (GET body is empty `""`, so the string ends with `.`).

| Item | Locked value |
|------|----------------|
| MAC | HMAC-SHA256 **lowercase hex**, no `sha256=` prefix |
| Timestamp header | `X-Deamon-Timestamp` (unix seconds, digits only) |
| Nonce header | `X-Deamon-Nonce` (8–128 chars; Plane sends a UUID) |
| Signature header | `X-Deamon-Signature` |
| Skew | ±60s on the CMS (`ops.agent.skew_seconds`) |
| Secret | Per-site `sites.agent_secret_encrypted`; CMS env `CONTROL_PLANE_AGENT_SECRET` |

Header names live in `App\Services\Agent\ControlPlaneAgentContract`. Signing is `App\Support\ControlPlaneAgentSignature`. **Coolify webhook HMAC is a different secret and different headers** (`X-Coolify-Signature`).

## Plane behaviour

| Piece | Role |
|-------|------|
| `SiteAgentClient` | Signs and GET-polls health; also themes / mail / **admins**. Never logs the secret. |
| `SiteHealthChecker` | Persists `last_health_at` + allowlisted summary (`deamon_version`, `active_theme_id`, `queue_ok`, …) and mirrors `site_status` onto `cms_site_status` / `cms_site_status_at`. |
| _Pattern_ | Per-site settings travel this way (signed push → site DB, CMS default, drift re-push from health) instead of Coolify env — [ADR-12](../decisions/adr-12-site-config-from-plane.md). |
| `SiteIdentityPusher` | Pushes Plane's `sites.name` through `POST /internal/control/v1/site/identity` (CMS **1.2.27+**) on rename, and from every health poll when the CMS reports a different `site_name`. Env `DEAMON_SITE_NAME` only seeds the CMS on first boot; renames never need env or a redeploy. Audit `site.name_pushed`. |
| `SiteEntitlementsAgent` | Pushes the site package (modules + limits) through `POST /internal/control/v1/entitlements`. See [site-packages.md](site-packages.md). |
| `SitePublishStateUpdater` | Writes the publish state through `POST /internal/control/v1/site/status`, then mirrors **what the CMS echoed**. See [ops-sites.md](ops-sites.md#yayın-durumu-cms-publish-state). |
| `CheckSiteHealthJob` | One site. Unique per site for 4 minutes. |
| `DispatchSiteHealthChecksJob` | Scheduler fan-out. |
| Schedule | Every 5–15 minutes (`CONTROL_PLANE_AGENT_POLL_MINUTES`, default 10). |

On-demand: operator / super_admin **Check health** on site edit (`POST /sites/{site}/health`). Viewer is forbidden.

### Sites without `agent_secret`

Import (Task 7) does **not** generate secrets. Poll is skipped. Payload status is `needs_secret` / `unknown`. Plane does not invent a secret. See [agent-secret-inject.md](../runbooks/agent-secret-inject.md).

Health checks never change `sites.status` (Plane's Coolify lifecycle). A timeout does not flip the site to `error`, and it does not clear a publish state Plane already knows.

## Fleet unhealthy KPI

Still **6** cards (the sixth is **Agent gizli anahtarı** — missing / unverified / ok; see [ops-sites.md](ops-sites.md#agent-secret-across-the-fleet)). **Unhealthy** is the union of:

- `sites.status = error` (Task 6, unchanged)
- Agent fail: timeout, bad signature (HTTP 401/403), `queue_ok=false`, HTTP/parse error
- Stale: last successful-or-failed poll older than `CONTROL_PLANE_AGENT_STALE_MINUTES` (default 30) **and** the site has a secret

`needs_secret` and `unknown` do **not** increment unhealthy (import leftovers).

The card and `/sites?health=unhealthy` share `Site::scopeUnhealthy()` (persisted `health_unhealthy`, status=error, stored agent-fail JSON, or the stale window). Verdicts are written on the health / inspect save — [ADR-10](../decisions/adr-10-health-app-filter-verdict.md). The list path does not walk payloads in PHP.

## Version gate (Task 5)

`ChannelSwitcher` reads `last_health_payload.deamon_version` (or `version`). When present and `DEAMON_MAIN_MINIMUM_VERSION` is set, `alpha`/`beta` → `main` is blocked below the floor. **Missing health still does not block.** Force remains Super Admin only.

## Out of scope

CMS route registration (Task 11 lives in `codron-co/deamon`). Theme agent client is [theme-agent-client.md](theme-agent-client.md). ZIP, Mailcow API, SSH, live Coolify env mutate of customer apps are out of scope.

## Mail configure + reverse proxy

Hostinger tokens stay in Plane (`mail_servers.api_token` encrypted). After a site is assigned a Hostinger mail server **and** at least one mailbox domain is bound (`site_mail_bindings`), Plane POSTs `{agent_base_url}/internal/control/v1/mail/configure` with the same HMAC as themes. Body has `enabled`, `provider`, `site_id`, `plane_base_url`, `mail_domain`, `mail_domains`, `webmail_url` — **never** the API token. Bindings are operator-selected on Infrastructure; primary-domain auto-match is only a first-time default.

CMS mailbox UI calls back to Plane `POST/GET/PATCH/DELETE /internal/site/v1/mail/mailboxes…` with `X-Deamon-Site` + HMAC of that site’s agent secret. Plane talks to Hostinger. Details: [mail-servers.md](mail-servers.md).

## Admin 2FA policy (CMS 1.2.119+)

Site detail → Altyapı → "Yönetici 2FA zorunluluğu" (`SiteTwoFactorPolicyController`, `SiteTwoFactorPolicyAgent`) and MCP `set_admin_two_factor` POST `{required, grace_days}` to `{agent_base_url}/internal/control/v1/security/two-factor` (GET reads `{required, grace_days, required_since, grace_ends_at, admins_total, admins_with_two_factor}`) with the same HMAC. Default is optional; the site admin cannot loosen it. No Plane DB state (the CMS holds the policy); each change is audited as `site.two_factor_policy.updated`. Older CMS answers 404 → "cms_too_old".

## Mobile app record

Site detail → Altyapı → "Mobil uygulama" and MCP `set_site_app` POST the app identity (iOS bundle, Apple team, Android package and fingerprints, supported tabs) to `{agent_base_url}/internal/control/v1/site-app/configure` with the same HMAC. No push key is sent. Older CMS answers 404 → "cms_too_old". Details: [push-gateway.md](push-gateway.md).
