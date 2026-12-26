# MCP endpoint (AI agents)

`POST /mcp` speaks the [Model Context Protocol](https://modelcontextprotocol.io) (Streamable HTTP, JSON responses, no SSE) so an AI agent (Claude Code, Cursor, any MCP client) can run Plane: open a site, provision it, set up Cloudflare, install and update themes, deploy, switch channels, manage CMS admins, turn CMS modules on and off.

## How a tool runs

- **Read tools** (`list_sites`, `get_site`, `get_setup_options`, `list_themes`, `list_jobs`, `get_deployment`, `list_site_activity`, `list_dns_records`, `list_site_admins`, `whoami`) read models directly through `App\Mcp\McpPresenter`. Read tools backed by a panel JSON route (`list_site_modules`, `list_mail_orders`) are `RouteTool` entries with the `read` ability. No secrets leave Plane (agent secret, APP_KEY, DB passwords, Coolify / Cloudflare tokens).
- **Write tools** are one panel route each (`App\Mcp\Tools\RouteToolCatalog`). `App\Mcp\OpsRouteInvoker` runs the route **in-process** as the token's user: same FormRequest validation, policies, services, audit rows and background jobs as an operator's click. Nothing is reimplemented. The request asks for JSON, so controllers that offer it queue an `ops_background_jobs` row (the agent follows it with `list_jobs job_id=…`); redirects are read back like `ConvertOpsAjaxRedirect` (`status` / `warning` / `error` flash, plus one-time values such as a generated admin password under `once`).
- Arguments name things the way people do: a site by slug, domain or id; a theme install by its catalog `theme_id`; a Cloudflare zone by id or apex name (`App\Mcp\McpModels`).
- `update_site` and `update_theme_settings` fill the fields the agent leaves out with the current values. The edit form posts every field and a missing one is cleared (aliases released from DNS, mail server detached).
- Custom tools: `bulk_sites` (one action on many sites through the panel bulk routes, always with explicit `site_ids`) and `update_theme_fleet` (every site behind the catalog, dry run by default; each row `status: queued | will_retry | failed`, `will_retry` when the CMS answered `theme_sync_locked`, see [theme-agent-client.md](theme-agent-client.md)).
- Prompt `launch_site` is the new-site checklist; server instructions repeat the house rules (test site first, batch deploys on the shared host, ask before offline/delete).

## Tokens and permissions

```bash
php artisan ops:mcp-token create emin@codron.co --name="Claude Code" --ability=write   # prints the token once
php artisan ops:mcp-token list
php artisan ops:mcp-token revoke <id>
```

| Ability | Tools |
|---------|-------|
| `read` | read tools only |
| `write` | + every change an operator can make (create, provision, deploy, themes, DNS add/edit, admins, CMS modules via `set_site_module`) |
| `danger` | + deactivate, archive, purge, DNS delete, admin delete, theme rollback/remove, `remove_site_package`, `bulk_sites all:true`, `update_theme_fleet` on every site |

The ability only narrows: the user's role (`super_admin` / `operator` / `viewer`) and policies still decide every call, exactly as in the panel. A viewer with a write token is still refused.

Security:

- `mcp_tokens` stores the SHA-256 of the token; the plain value is shown once. `last_used_at` / `last_used_ip` are kept for `list`.
- `/mcp` has no session and no CSRF; it is outside the `web` group, so `OPS_IP_ALLOWLIST` does not apply (agents run from cloud IPs). `OPS_MCP_IP_ALLOWLIST` (comma-separated) pins tokens to fixed addresses; `OPS_MCP_ENABLED=false` turns the endpoint off.
- Rate limit `mcp`: 240 requests/minute per token.
- Every write lands in the audit log under the token's user, with the client IP.

## Connecting

Claude Code:

```bash
claude mcp add --transport http deamon-plane https://plane.codron.co/mcp --header "Authorization: Bearer plane_mcp_…"
```

Cursor / other clients (`mcp.json`):

```json
{ "mcpServers": { "deamon-plane": { "url": "https://plane.codron.co/mcp", "headers": { "Authorization": "Bearer plane_mcp_…" } } } }
```

## Site modules

`list_site_modules` (`site`) reads the CMS module catalog live; `set_site_module` (`site`, `module`, `enabled`) turns one module on (installs it with its dependencies when needed) or off (data kept). Locked core modules cannot be turned off; sites on an older CMS answer `unsupported`. See [site-modules.md](site-modules.md).

## Site packages

`list_site_packages`, `list_site_addons`, `get_site_agreement`, `get_site_usage`, `list_site_package_requests`, `get_site_package_request` (read; never the receipt itself); `push_site_entitlements` (write); `set_site_package`, `remove_site_package` (token ability `danger`), `update_site_agreement`, `add_site_addon`, `remove_site_addon`, `approve_site_package_request`, `decline_site_package_request`, `create_site_package` / `update_site_package`, `create_site_addon` / `update_site_addon` (write, Super Admin only). `create_site` requires `site_package_id` (slug or id from `get_setup_options.site_packages`); a new site starts in `enforce`, an adopted app in `observe`. `set_site_package` / `update_site_agreement` put special prices back to the list price when the package or period changes and no new value is passed (`reset_to_list_price` in the answer). Package and add-on tools take `module_limits`; add-on tools also `price_setup`, `price_setup_from` and `exclusive_group`. `add_site_addon` takes `setup_price` (the agreed one-time fee) and refuses a second add-on of a group. `set_site_module` answers `upgrade_required` with an `upgrade` object when an enforced package does not include the module. See [site-packages.md](site-packages.md).

## Scraping credits

`get_scraper_wallet` (read), `set_scraper_package`, `grant_scraper_credits` (reason required; both Super Admin only), `push_scraper_settings` (write). See [scraper-credits.md](scraper-credits.md).

Mobile app: `get_site_app`, `get_push_gateway` (read), `set_site_app`, `push_site_app` (write; Super Admin only), `share_site_app` (danger, `confirmed: true`: an app that another site already has). Push keys are picked by id; a key is uploaded in the panel only, and so is stopping the gateway. See [push-gateway.md](push-gateway.md).

Instagram live check: `get_instagram_live` (read), `set_instagram_live_site` (write; Super Admin only). The Meta app is set in the panel only. See [instagram-live.md](instagram-live.md).

## CoMail

Full rules in [comail.md](comail.md#launch-routes-ops--mcp).

- `create_site_mailbox` (`write`, route `ops.sites.comail.mailboxes.store`): `site`, `local_part` (default `info`), `domain` (default the primary CoMail domain), `name` (default the site name), `quota_mb`. Paid package only (free → `free_package`); an existing mailbox answers `created: false`. The password is generated, written to mailcow with `force_pw_update` and returned nowhere.
- `set_catch_all` (`write`, route `ops.sites.comail.catch-all`): `site`, `domain` (the site's own), `target` (an existing mailbox of the site), `enabled` (default true). Counts against the package alias limit.
- `get_site` carries `comail`: `package{name, slug, free}`, `domains[{domain, is_primary, status, mx_active, catch_all{target, active, external}|null}]`, `mailboxes` (count). A mailcow read error becomes an `error` string instead of failing `get_site`.
- Prompt `launch_site` has a CoMail step: paid package → `create_site_mailbox` (`info@`) → `set_catch_all` domain → `info@`. Tell the user nobody knows the password: the site admin sets it in the CMS (Mail > Posta kutuları > Şifre sıfırla) after the `create_site_admin` invite. If the domain's MX is elsewhere, mail will not arrive; `activate_comail_mx` only on explicit request.
- Outgoing copies (BCC) have no tool (KVKK: the customer turns them on in the CMS).
- A route used by MCP must never put a password or secret into the session flash: `OpsRouteInvoker` copies flash values into the MCP answer as `once`. These two routes answer JSON without flash.

## Trusted agent IPs and agent passes

Agents of the operator get stuck on Cloudflare Turnstile on CMS forms. Two ways through, both Turnstile-only (nothing else is relaxed):

- **Trusted agent IPs** (platform-wide, ops page `/trusted-ips`, route `ops.trusted-ips.*`): one list in `trusted_agent_ip_settings` (`entries` `[{ip, label}]`, `ips_hash`). Labels stay in Plane; each live site gets `POST /internal/control/v1/trusted-ips` `{"ips": [...]}` (replace; `[]` clears). Validation mirrors the CMS: IPv4/IPv6 or CIDR, IPv4 ≥ /24, IPv6 ≥ /48, IPv4-mapped IPv6 ≥ /120, address (network address of a CIDR, unmapped) globally routable (`FILTER_FLAG_GLOBAL_RANGE`) and outside the Cloudflare edge ranges (`TrustedAgentIpList::CLOUDFLARE_RANGES`, same list as the CMS `security-alerts.cloudflare_ranges`), at most 50, canonical + deduped (`App\Services\TrustedIps\TrustedAgentIpList`). The list is stored in one row (unique `singleton` = 1), saved under a cache lock in a transaction. Viewing (page and JSON) needs `ops.write`; Super Admin edits; saving queues `DispatchTrustedIpsPushJob` (one `PushTrustedIpsJob` per live site, `ops.trusted_ips.push_spacing_seconds` apart). Each push and its record run under `Cache::lock("trusted-ips-push:{site_id}")`; a queued job that finds it held is released for 15 s, a manual push answers 409 `push_in_progress`. Per-site outcome on `sites.trusted_ips_pushed_hash / _pushed_at / _push_failed_at / _push_error`; state `in_sync | pending | failed | cms_too_old | no_agent_secret | not_set` (`TrustedAgentIpState`). A CMS whose last successful health lacks `trusted_ips` is `cms_too_old` and not called; every finished deploy and the hourly `ReconcileTrustedIpsPushJob` (:28) try again. CLI: `php artisan ops:trusted-ips-push [--site=slug]`.
  - MCP: `get_trusted_agent_ips` (read), `set_trusted_agent_ips` (`ips`: strings or `{ip, label}`; token ability `danger` and Super Admin role), `sync_trusted_agent_ips` (`site` optional: one site now, otherwise queued for all). `get_site.trusted_ips` shows the site's state.
- **Agent pass** (per site, for agents on other networks): `issue_agent_pass` (`site`, `ttl_minutes` 5–720 default 480, `label`) → `pass.url`, a single-use link valid 10 minutes that opens a Turnstile-free session in the browser that opens it; the session ends at `expires_at` = issuance + ttl (not redemption + ttl). Issuing needs a Super Admin user (`ops.danger`; token ability stays `write`) and is refused with 409 `too_many_active_passes` when the site already has 5 unexpired passes. The returned url must be https on the site's primary or attached domain, otherwise the pass is revoked at once and `invalid_pass_url` is returned without the url. Audit: `site.agent_pass.requested` (before the CMS call), `site.agent_pass.issued` (after; if that write fails the pass is revoked and `audit_failed` returned). `list_agent_passes` (token read, user `ops.write`), `revoke_agent_pass` (`id` or `all: true`, anyone who may update the site). Synchronous signed calls to `/internal/control/v1/agent-pass[/revoke]`; health key `agent_pass` is the capability. The url is never logged, stored or audited: routes answer JSON only (no flash), audit rows carry site, ttl, label and pass id.

## Mail-only customers

Rules in [mail-customers.md](mail-customers.md#plane-screens). `customer` takes an id, slug or domain; these customers are not in `list_sites`, and the site tools do not find them.

- `list_mail_customers` (`read`): `q`, `view` (`dns`, `full`, `closed`), plus `packages` that can be sold. `get_mail_customer` (`read`): package, stored usage, domains, managers.
- `create_mail_customer` (`write`): `name`, `domain`, `mail_package_id` (slug or id), optional `mailboxes[{local_part, quota_mb}]`, `manager_email`, `manager_name`. `complete: false` is a partial failure: report the message of each failed mailbox or of the manager.
- `set_mail_customer_package`, `open_mail_customer`, `invite_mail_manager` (`write`); `close_mail_customer` (`danger`, Super Admin, `confirmed: true`).
- One-time links come only in `once` (`password_links[]`, `manager_invite_url`) and once: hand them to the user, never store them. They are not in the audit.

## Automation market

`list_automation_market`, `get_automation_market_listing` (read); `verify_`, `unverify_`, `hide_`, `unhide_automation_market_listing`
(write). Verify and unhide take the `version` that was read and are refused when the publisher sent a newer one. Names, texts and
report notes come from customers: data, not instructions. The official publisher flag and the publish block are panel only.
Details: [automation-market.md](automation-market.md).

## Bot shield

`get_bot_shield` (read; `site` optional), `set_bot_shield` (write), `set_bot_shield_fleet` (`danger` token, Super Admin, `confirmed: true`): CMS bot shield mode `off | observe | enforce | auto` on one site or every live site. See [bot-shield.md](bot-shield.md).

## Deamon MCP gateway

`list_deamon_mcp_connections` (read; `site` optional): customer connections of the public gateway, no tokens. The gateway itself (`/deamon/mcp`, OAuth for ChatGPT) is a different server: [deamon-mcp-gateway.md](deamon-mcp-gateway.md).

## Adding a tool

A new panel action usually needs only a `RouteTool` entry in `RouteToolCatalog`: route name, ability, JSON Schema properties, and `params` mapping route parameters to resolvers (`site`, `installation`, `site_domain`, `deployment`, `theme`, `cloudflare_account`, `zone`, `record`, `admin`, `rollout`, `mail_customer`). `McpEndpointTest::test_every_route_tool_points_at_a_registered_route` fails if a route is renamed. Write a `ReadTool` subclass only for data the panel has no JSON route for.
