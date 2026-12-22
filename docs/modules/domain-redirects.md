# Extra domains → primary domain (301)

Why: Google Ads suspended the Beyazoğlu Otomotiv account for "cloaking" (2026-12): beyazoglu.tr and
beyazoglu.com.tr served the same site as beyazogluotomotiv.com with HTTP 200 (duplicate site). Every
extra host of a site can answer with a **301 to the same path and query on the primary** (GET/HEAD).
New hosts start on; hosts that existed before the migration start off for non-www hosts (turn each on
per site), www rows start on.

## Where the redirect lives: Traefik labels (decision)

| Option | Verdict |
|---|---|
| **(a) Traefik labels Plane writes** (`DockerImageLabels`) | **Chosen.** Plane already writes the full label set of every Docker Image site app on each domain change (`CoolifyApplicationService::setDomains` → `custom_labels`, read-only labels off); works with Cloudflare DNS-only records and any CMS version. |
| (b) Cloudflare Single Redirect | Rejected: records are DNS-only (proxied=false), the rule only runs behind the proxy; needs a Rules token scope and care for mail subdomains. |
| (c) CMS middleware | Rejected: reaches customers only with a CMS beta release; depends on the CMS version of each site. |

Per redirected host `i` the labels add, next to the host's normal routers:

```
traefik.http.middlewares.to-primary-<uuid>.redirectregex.regex=^https?://[^/]+
traefik.http.middlewares.to-primary-<uuid>.redirectregex.replacement=https://<primary>
traefik.http.middlewares.to-primary-<uuid>.redirectregex.permanent=true
traefik.http.routers.redirect-http-<i>-<uuid>.rule=Host(`h`) && PathPrefix(`/`) && (Method(`GET`) || Method(`HEAD`))
    && !PathPrefix(`/.well-known/acme-challenge/`) && !PathPrefix(`/internal/`) && !PathPrefix(`/webhooks/`)
    && !PathPrefix(`/payments/`) && !PathPrefix(`/analytics/`) && !Path(`/up`) && !Path(`/csp-report`)
traefik.http.routers.redirect-https-<i>-<uuid>.… (same rule, tls, letsencrypt)
```

- Traefik replaces only the matched scheme+host, so path and query stay; no `$` in the label (compose
  would read it as a variable). http goes straight to `https://<primary>` (one hop).
- The longer rule wins over the normal `Host() && PathPrefix(/)` router, which still serves other
  methods (POST callbacks), the ACME HTTP-01 challenge, `/internal/` (every signed Plane → site agent
  path, `ControlPlaneAgentContract`, so a redirected `agent_base_url` keeps working) and the CMS's own
  bypass list (`RedirectToCanonicalHost`: webhooks, payments, analytics, `/up`, `/csp-report`).
- Compose apps (none left since 2026-10-26) get no redirect: Coolify writes their labels.

## Which hosts (`Site::primaryRedirectHosts()` / `primaryRedirectStates()`)

Every operator host except (reason in `list_domain_redirects.note`): the primary; `off` rows; the
`temporary` preview; `zone_pending` hosts (own Cloudflare zone waiting for NS); `generated` wildcard
hosts; and **all** hosts when `kill_switch` (`DEAMON_DOMAIN_REDIRECTS=off`), `site_waiting_on_dns`
or `canonical_mismatch`.

CMS canonical (loop guard): before every label write `SiteCanonicalCheck` GETs `https://<primary>/`
without following redirects (5 s) and stores `sites.cms_canonical_host`. 2xx = the CMS canonical is
the primary; 3xx to another host (e.g. `www.<primary>`) = mismatch, and **no** redirect is written for
the site (Traefik www.x → x against CMS x → www.x would loop). Fix the CMS canonical or make the
www host the primary in Plane, then re-apply. While the canonical is unknown (new site, check failed)
only the www twin of the primary is skipped (`canonical_unknown`); the CMS already 301s that twin.

Columns: `site_domains.redirect_to_primary` (default true; migration `2026_12_22_120000` sets
existing non-www extra hosts false), `sites.cms_canonical_host` / `cms_canonical_checked_at`
(`2026_12_22_120100`). The panel spells out "www.x still redirects while x is off".

The labels are rewritten wherever Plane already writes domains: add/remove domain, make primary,
DNS confirm, app-health "bind domains", provisioning. Labels reach the container only on the next
deploy (Coolify recreates it; Docker Image rolling update, no downtime).

## Operating it

- Panel: site page → Alan adları → "Birincile yönlendir (301)" switch per extra host (writes labels,
  queues a redeploy through the waiting-deploy line).
- MCP: `set_domain_redirect {site, domain, enabled}` (write, audited `site.domain_redirect_updated`);
  `list_domain_redirects {site?, probe?}` (read; `probe: true` requests each host once, 5 s, max 40
  hosts for one site and 10 without `site`: `verdict` redirect_ok / duplicate / other / error and
  `source` traefik / cms / unknown: Traefik's redirect is text/plain without cookies, the CMS sets
  cookies / `Cache-Control: private` and says "Redirecting to").
- Fleet: `bulk_sites {action: apply_domain_redirects, sites: [...]}` writes labels only (job
  `sites.bulk_domain_labels`, audit `site.domain_labels_applied`), then `bulk_sites {action: deploy}`
  in one batch (shared host CPU).
- `tag-images.sh` only re-adds `deamon-retry` / `deamon-fast` to a label set missing them; it leaves
  the redirect routers alone.

## Rollout

1. Plane `alpha` push (migration runs; nothing changes on sites until their labels are rewritten).
2. deamon-test: `bulk_sites apply_domain_redirects sites:[test]` → `deploy` → `list_domain_redirects
   site:test probe:true`; curl `http://` and `https://` of the www host with a path + query, check
   `/internal/control/v1/health` still answers on it, check Let's Encrypt renewals in the Traefik log.
3. Beyazoğlu (`beyazogluotomotiv`): `set_domain_redirect` on for beyazoglu.tr and beyazoglu.com.tr
   (existing hosts start off), check `list_domain_redirects site:beyazogluotomotiv` shows no
   `canonical_mismatch`, then deploy and probe. Then cukurova-profil, vizyonumre, then the fleet.

## Rollback

- One host: `set_domain_redirect enabled:false` (or the switch) → labels without its router, redeploy.
- Whole fleet: set `DEAMON_DOMAIN_REDIRECTS=off` on Plane (config cache refresh / Plane redeploy) →
  `bulk_sites apply_domain_redirects` (labels without redirect routers) → `bulk_sites deploy`.
  Back on: `on`, then the same two steps. Code revert is not needed; the columns can stay.
