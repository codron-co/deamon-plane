# Extra domains → primary domain (301)

Why: Google Ads suspended the Beyazoğlu Otomotiv account for "cloaking" (2026-12): beyazoglu.tr and
beyazoglu.com.tr served the same site as beyazogluotomotiv.com with HTTP 200 (duplicate site). Every
extra host of a site now answers with a **301 to the same path and query on the primary**, unless an
operator turns that off per host.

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
traefik.http.routers.redirect-http-<i>-<uuid>.rule=Host(`h`) && PathPrefix(`/`) && !PathPrefix(`/.well-known/acme-challenge/`) && !PathPrefix(`/internal/`)
traefik.http.routers.redirect-https-<i>-<uuid>.… (same rule, tls, letsencrypt)
```

- Traefik replaces only the matched scheme+host, so path and query stay; no `$` in the label (compose
  would read it as a variable). http goes straight to `https://<primary>` (one hop).
- The longer rule wins over the normal `Host() && PathPrefix(/)` router, which still serves the
  ACME HTTP-01 challenge and `/internal/` (every signed Plane → site agent path,
  `ControlPlaneAgentContract`), so a redirected `agent_base_url` keeps working.
- Compose apps (none left since 2026-10-26) get no redirect: Coolify writes their labels.

## Which hosts (`Site::primaryRedirectHosts()`)

Every operator host except: the primary; rows with `redirect_to_primary = false`; the temporary
preview; a host whose own Cloudflare zone still waits for nameservers (`zonePending`); Coolify's
generated wildcard hosts; and **all** hosts while the site waits on DNS (Coolify then serves only the
preview). `www.<primary>` is redirected like any extra host. New rows start on
(`site_domains.redirect_to_primary`, default true; migration `2026_12_22_120000`).

The labels are rewritten wherever Plane already writes domains: add/remove domain, make primary,
DNS confirm, app-health "bind domains", provisioning. Labels reach the container only on the next
deploy (Coolify recreates it; Docker Image rolling update, no downtime).

## Operating it

- Panel: site page → Alan adları → "Birincile yönlendir (301)" switch per extra host (writes labels,
  queues a redeploy through the waiting-deploy line).
- MCP: `set_domain_redirect {site, domain, enabled}` (write, audited `site.domain_redirect_updated`);
  `list_domain_redirects {site?, probe?}` (read; `probe: true` requests each host once:
  `redirect_ok` / `duplicate` / `other` / `error`, max 40 hosts per call).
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
3. Beyazoğlu (`beyazogluotomotiv`), then the other sites with extra domains, then the fleet.

## Rollback

- One host: `set_domain_redirect enabled:false` (or the switch) → labels without its router, redeploy.
- Whole feature: revert the commit and run `bulk_sites apply_domain_redirects` + `deploy` with the
  old code (labels go back to plain routers). The column can stay; down-migration drops it.
