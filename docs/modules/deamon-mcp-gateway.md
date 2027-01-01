# Deamon MCP gateway (one public ChatGPT plugin for every site)

Every Deamon CMS (2.0.0+) has its own admin MCP server at `https://<site>/mcp/admin` with an OAuth 2.1
server (CMS `docs/modules/admin-mcp.md`). A public ChatGPT plugin can only have one server URL, so
Plane brokers: one public MCP endpoint, the customer names their site, approves on the site, and Plane
forwards every MCP call to that site with the site's token.

Public base (issuer): **`https://mcp.codron.co/deamon`** (shared host; other CodRon products get other
path prefixes there, routed to other apps). Default when unset: Plane's own URL + `/deamon`, so it also
works on `https://plane.codron.co/deamon` for testing. Stored in Plane's DB (`deamon_mcp_settings`),
never in env: Plane panel → **Deamon MCP** (Super Admin) or `php artisan plane:deamon-mcp-url https://mcp.codron.co`
(a bare origin gets `/deamon`; any other path is refused because the routes are fixed under `/deamon`).
The reverse proxy must pass `/deamon/*` (and the well-known paths below) to Plane **without stripping the prefix**.

### Production proxy requirements

- Forward **only** `/deamon/*`, `/.well-known/oauth-protected-resource/deamon[/mcp]`, `/.well-known/oauth-authorization-server/deamon` and (if this product owns it) `/.well-known/openai-apps-challenge` from `mcp.codron.co` to Plane. Nothing else of Plane (panel, `/mcp`, `/internal/*`, webhooks) may be reachable on that host.
- The proxy must **append** the client address to `X-Forwarded-For` (never pass a client-supplied value through unchanged) and set `X-Forwarded-Proto: https`.
- Set `TRUSTED_PROXIES` explicitly in production to the proxy addresses (Plane's default `*` trusts any `X-Forwarded-For`, which would let a caller pick the IP that the per-IP and per-network limits count).

## Endpoints

Every advertised URL is built from the base; the routes themselves answer on any host that reaches Plane.

| Path | What |
|------|------|
| `POST /deamon/mcp` (also `POST /deamon`) | MCP Streamable HTTP, stateless proxy. GET/DELETE → 405 `Allow: POST`. |
| `GET /.well-known/oauth-protected-resource/deamon/mcp` | RFC 9728 (path-inserted). Also `/deamon/.well-known/oauth-protected-resource[/mcp]` and `/.well-known/oauth-protected-resource/deamon`. `resource` = `<base>/mcp`. |
| `GET /.well-known/oauth-authorization-server/deamon` | RFC 8414 (path issuer). Also `/deamon/.well-known/oauth-authorization-server`. |
| `POST /deamon/oauth/register` | DCR (RFC 7591), 10/min per IP. Only allowlisted redirect URIs (below). |
| `GET /deamon/oauth/authorize` | Customer page: "Deamon sitenizi ChatGPT'ye bağlayın", one field "Sitenizin adresi". Language of this page and the error pages: Turkish when the browser's first `Accept-Language` is `tr*` or the header is missing, English ("Connect your Deamon site to ChatGPT") otherwise. |
| `POST /deamon/oauth/authorize/{id}` | Site lookup → redirect to the site's consent page. |
| `GET /deamon/oauth/site-callback` | Plane's redirect URI at every site. |
| `POST /deamon/oauth/token` | `authorization_code` (PKCE S256) and `refresh_token`, 60/min per IP. |
| `POST /deamon/oauth/revoke` | RFC 7009, always 200. |
| `GET /.well-known/openai-apps-challenge` and `/deamon/.well-known/openai-apps-challenge` | OpenAI apps domain verification: plain text, 404 when unset. |
| `GET /deamon/privacy`, `/deamon/terms`, `/deamon/support` | Plugin listing pages (`LegalController`, views `deamon-mcp/legal/*`): English for non-Turkish browsers, Turkish otherwise; `?lang=en\|tr` gives a stable link per language. These are the privacy, terms and support URLs of the ChatGPT plugin listing (OpenAI links the `?lang=en` URLs; keep them unchanged). `?app=claude` (values `chatgpt` default, `claude`) renders the same pages for the Claude Connectors Directory: "Deamon for Claude", Anthropic instead of OpenAI on the privacy page, Claude connection steps on the support page (directory, custom connector `https://mcp.codron.co/deamon/mcp`, Claude Code); layout links keep `app=claude`. The demo page ignores `app` and is not linked from the Claude pages. |

Plane's root `/.well-known/oauth-*` stay unused (shared host). Plane's staff MCP (`/mcp`, bearer
`plane_mcp_…`) is separate and unchanged. All routes are in `routes/deamon-mcp.php`, outside the `web` group:
no Plane session, no XSRF cookie, no `OPS_IP_ALLOWLIST`.

### Redirect URIs (DCR)

Only these, exact match (`DeamonMcpOAuthServer::KNOWN_REDIRECT_URIS`):

- ChatGPT `https://chatgpt.com/connector_platform_oauth_redirect` (OpenAI Apps SDK auth docs: the stable URI when the server supports RFC 9207 `iss`, which we do) and the documented per-connection form `https://chatgpt.com/connector/oauth/{callback_id}`.
- Claude `https://claude.ai/api/mcp/auth_callback`, `https://claude.com/api/mcp/auth_callback`.
- Loopback for desktop clients: `http(s)://localhost|127.0.0.1|[::1]`, any port and path.
- Extra exact https URIs the Super Admin adds on the Deamon MCP page (`extra_redirect_uris`, at most 20; e.g. an OpenAI review redirect if OpenAI asks for one). Removing one stops existing clients that use it.

Anything else: 400 `invalid_redirect_uri`. Brand names (ChatGPT, OpenAI, Claude, Anthropic) in `client_name` are refused with an extra URI. The authorize page names the app from the redirect URI only (ChatGPT / Claude / "bu bilgisayardaki bir uygulama" / the extra URI's host), never from `client_name`, and warns for loopback and extra URIs.

DCR caps on never-used registrations (pruned after 1 h): 20 per IPv4 /24 or IPv6 /64 per day; per redirect target ChatGPT 200, Claude 200, extra 50, loopback 50 (a registration counts under its least trusted URI), so local apps cannot use up the room ChatGPT needs. Exception: claude.ai registers a new client per connection, server side, from Anthropic's published egress (`160.79.104.0/21`, `153.61.208.0/20`, [source](https://platform.claude.com/docs/en/api/ip-addresses); `DeamonMcpOAuthServer::ANTHROPIC_EGRESS_RANGES`), so a registration whose redirect kind is `claude` from an IPv4 address in those ranges skips the per-network cap; the Claude per-kind cap of 200 still applies. Other kinds from those ranges, and Claude registrations from other networks, are capped as usual. Update the constant if Anthropic changes the list.

## Flow

1. ChatGPT discovers the metadata (401 + `WWW-Authenticate: Bearer resource_metadata="<origin>/.well-known/oauth-protected-resource/deamon/mcp"`), registers over DCR and opens `/deamon/oauth/authorize`.
2. Plane validates the client and exact redirect URI (error page, never a redirect, when they do not match), then `response_type=code`, PKCE `S256`, `state`, `resource` (errors go back to the client with `error`, `state`, `iss`). A pending row `deamon_mcp_authorizations` is created (15 min) and bound to the browser by its own cookie `deamon_mcp_binding` (random, path `/deamon`, HttpOnly, SameSite=Lax, Secure on https; stored as SHA-256), not by Plane's session. The form carries an HMAC of binding + request id instead of a CSRF token.
3. The customer types `izyem.com` (`https://`, `www.`, paths and IDN are normalized). Plane looks it up among **its own** sites: `sites.primary_domain` or a non-temporary `site_domains.domain`. Unknown or ineligible: "Bu adres bir Deamon sitesi değil ya da henüz bu özelliğe sahip değil." (no detail, no site list).
4. Eligible = `status` active, CMS `published`, reported CMS version ≥ `ControlPlaneAgentContract::MCP_GATEWAY_MIN_VERSION` (2.0.0; unknown version is allowed through to the probe). Plane reads `https://<primary or www>/.well-known/oauth-protected-resource/mcp/admin` (no redirects, 8 s); `resource` must be `https://<a host Plane has for this site>/mcp/admin` and the authorization server the same origin. That origin is cached in `deamon_mcp_site_clients` (re-probed after 24 h) and is the only URL Plane ever calls for the site.
5. Plane registers itself once per site over the site's DCR (`client_name` "CodRon Deamon Bağlantısı", redirect `<base>/oauth/site-callback`, cached client id; registered again when it was never used for 20 h, because the CMS deletes unused registrations after 24 h, or after `invalid_client`). Then it redirects to `<site>/admin/oauth/mcp/authorize` with PKCE S256 (verifier encrypted on the pending row), a random `state` (SHA-256 on the row), `scope=mcp:admin offline_access` and the site's `resource`.
6. The site shows its own login and consent. On the callback Plane checks the state hash, the session binding and `iss` (must be the site origin); the state is single use. `error=access_denied` → ChatGPT gets `error=access_denied&state&iss`. Otherwise Plane exchanges the code at `<site>/oauth/mcp/token`, stores the site access and refresh tokens **encrypted** (`encrypted` casts) on a new `deamon_mcp_connections` row, together with the verified site origin, and sends ChatGPT its own code (60 s, single use, SHA-256) with the original `state` and `iss`. A refused exchange (e.g. the CMS connection limit) shows the site's reason and a "Uygulamaya dön" button (→ `access_denied`) and is audited (`deamon_mcp.site_exchange_failed`).
7. ChatGPT exchanges the code: Plane access token `dgw_…` (1 h, SHA-256 on the connection row) + refresh token `dgwr_…` (30 days, `deamon_mcp_refresh_tokens`). Refresh rotates; a used refresh token within 30 s (successor unused) gets a new pair once; later reuse revokes the connection and its chain. A replayed authorization code revokes the connection it produced. Client, expiry, redirect URI, PKCE and resource are checked before the code is (atomically) burnt, so a wrong verifier does not destroy a valid code.

## Proxy

`App\Services\DeamonMcp\DeamonMcpGateway`: bearer (checked before the body is read) → active connection → site
(re-checked eligible, origin still one of its hosts and equal to the origin stored on the connection, else the
connection turns `broken` with `origin_changed` and the customer links again) → `POST <site origin>/mcp/admin` with the site bearer, `Accept: application/json, text/event-stream`,
body unchanged, `Mcp-Session-Id` / `Mcp-Protocol-Version` / `Mcp-Method` / `Mcp-Name` / `Last-Event-ID` forwarded
(MCP 2026-07-28 clients such as OpenAI's plugin scanner send `Mcp-Method`/`Mcp-Name`; the site rejects their
requests with 400 "header mismatch" when these are missing). The answer comes back with
its status, body, `Content-Type` (only `application/json` or `text/event-stream`; anything else is a 502), `Mcp-Session-Id`, `Mcp-Protocol-Version`, `Retry-After`, plus `X-Content-Type-Options: nosniff`.
Responses are buffered (not streamed): fine for the CMS, which answers JSON/short SSE.

- Site token near expiry (60 s) → refreshed first; site 401 → one refresh + one retry. Refresh runs under a cache lock per connection; a second caller uses the token the first one got. A refused refresh (`invalid_grant`/`invalid_client`) or a 401 on a fresh token marks the connection `broken` and answers 401 + `WWW-Authenticate` so ChatGPT re-authenticates. A site that is down answers 502 (JSON-RPC error, connection kept).
- Limits: request 2 MB (413; JSON-RPC only, files go through the CMS upload link), read with a cap so a chunked body cannot exceed it; response 8 MB (502; curl aborts a chunked answer past the cap); no redirects; 120 requests/min per connection (429 + `Retry-After`; the site enforces the real package tiers), 600/min per IP before auth.
- Worker protection (Plane's FPM pool is shared with the panel and site agents): at most 2 in-flight calls per connection (429, `Retry-After: 2`) and 4 in total (503, `Retry-After: 5`), atomic cache-lock slots that expire after 45 s (`DeamonMcpConcurrency`). Site call 25 s (connect 5 s), refresh 10 s (lock wait + call); every call is cut to what is left of a 38 s budget per request, so the worst case (call → 401 → refresh → retry) stays under 40 s.
- Client input never becomes a URL: no header, body field or `Host` changes the target.
- Claude connections (the connection's DCR client has `redirect_kind` `claude`) do not get `DeamonMcpGateway::CLAUDE_HIDDEN_TOOLS` (`newsletter_save_campaign`, `newsletter_send_campaign`, `scraping_balance`, `scraping_estimate`, `scraping_get_results`, `scraping_list_runs`, `scraping_start`, `set_product_image_from_chat`; Anthropic directory review: third-party scraped personal data and a ChatGPT-only file parameter; the newsletter tools send bulk email to real people; owner's decision 2027-01-01). ChatGPT connections (`redirect_kind` `chatgpt`) likewise do not get `CHATGPT_HIDDEN_TOOLS` (the two newsletter tools and the five scraping tools; OpenAI app review marked them "needs further review" on 2027-01-01, owner asked to hide them on both clients); `set_product_image_from_chat` stays for ChatGPT. They are removed from `result.tools` of the already-buffered answer (JSON, JSON-RPC batch, and single-line SSE `data:` fields; answers that do not parse or list none of them pass through byte for byte; size limits apply before this). A `tools/call` for one of them is answered by the gateway with JSON-RPC error `-32602` "Unknown tool: <name>" (HTTP 200, request id) without calling the site; a batch that calls one anywhere is refused as a whole (one error, id `null`) instead of being split. Loopback and extra connections are unchanged, and the tools stay available on the site's own `/mcp/admin`.

## Data

| Table | Holds |
|-------|-------|
| `deamon_mcp_settings` | one row: `public_base_url`, `openai_challenge_tokens` (`{"deamon": "…", …}`), `extra_redirect_uris` |
| `deamon_mcp_clients` | DCR clients (public): `registered_net`, `redirect_kind`; never-used ones pruned after 1 h |
| `deamon_mcp_site_clients` | per site: verified origin + resource, Plane's client id at the site |
| `deamon_mcp_authorizations` | pending request + Plane code (hashes, encrypted PKCE verifier) |
| `deamon_mcp_connections` | site, client, verified `site_origin`, status `active / revoked / broken`, site tokens (encrypted), Plane access hash, last used |
| `deamon_mcp_refresh_tokens` | Plane refresh hashes, rotation chain |

Nothing logs a token, code or verifier. Audit rows: `deamon_mcp.connected`, `.revoked` (reason, e.g. `refresh_reuse`, `code_reuse`, `staff_revoked`), `.broken`, `.site_exchange_failed`, `.settings_updated` (subject = site).

## Staff

- Panel **Deamon MCP** (`/deamon-mcp`, `ops.write`): connections (site, app + redirect host, connected, last used, status + reason), "İptal et" (revokes the Plane tokens and, best effort, the site refresh token at `<site>/oauth/mcp/revoke`). Settings card (Super Admin): public base URL, OpenAI tokens (`key=token` per line; a bare token is `deamon`), extra redirect URIs.
- Plane MCP tool `list_deamon_mcp_connections` (read; optional `site`).
- `php artisan plane:openai-challenge <token> [--plugin=deamon] [--clear]`, `php artisan plane:deamon-mcp-url [url] [--clear]` (prints the advertised URLs).

## OpenAI domain verification

`/.well-known/openai-apps-challenge` is host-level: on a shared host only one app can own that root path
(the reverse proxy sends it to one backend), and it returns one value. Plane stores several tokens but serves
only the `deamon` one. If OpenAI issues one token per domain, one token at the root serves every product on
`mcp.codron.co`; if it issues one per plugin, products on the same host cannot all verify at the root and each
needs its own host (or the proxy must route the root path per verification).

## CMS side

- The consent page shows `plane.codron.co` / `mcp.codron.co` as an unknown host with a red warning (heading = host). Planned CMS change: treat the gateway's site-callback host as a known app ("Deamon ChatGPT bağlantısı (CodRon)").
- The CMS replaces an earlier connection of the same admin + same client: one site admin linking the site from two ChatGPT accounts keeps only the newest; the older Plane connection turns `broken` on its next call.

## Tests

`tests/Feature/DeamonMcpGateway/*` (site faked with `Http::fake`): full flow, discovery + base URL, eligibility,
SSRF (client URLs ignored, probe host check), PKCE, code reuse, refresh rotation + reuse revoke, redirect URI,
DCR hardening and caps, state tampering / session binding / `iss`, site denial and refusal, expiry, 401 → refresh
→ retry, broken connection, SSE and headers, rate limit, size limits, OpenAI challenge, panel, staff MCP tool.
