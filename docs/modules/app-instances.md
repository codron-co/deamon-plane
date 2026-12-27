# App instances: own application or shared pool

Where a site runs. Today every site has its own Coolify application (`dedicated`). A
`pool` is one application that serves many sites. This is stage 1: records, the guard and
the tenant record. Nothing is sent to a pool yet and no screen offers one.

## Tables

`app_instances`: `kind` (dedicated, pool), `name`, `channel`, `coolify_uuid` (unique),
`conflict_uuid`, `status` (pending, active, conflict). `sites.app_instance_id` points at
it (delete is restricted), `sites.tenant_revision` counts tenant records sent.

- Code keeps reading `sites.coolify_app_uuid`. `SiteAppOwnership` mirrors it onto the
  site's own row in the same transaction as every site save.
- One application, one site: a uuid another site holds (archived sites count, their
  application runs until purge) or a pool owns is refused on save, `saveQuietly()`
  included. The unique index stops two saves racing. Raw `DB::table('sites')` writes skip
  this; do not write `coolify_app_uuid` that way.
- A pooled site has no `coolify_app_uuid`.

Sites that shared a uuid before the migration keep their rows. Both get status `conflict`
and stay off Coolify until one lets go:

```
php artisan ops:app-instances                  # pools, shared uuids, missing records; exit 1 when something is wrong
php artisan ops:app-instances --release=<slug> # take this site off the shared application (Plane row only)
php artisan ops:app-instances --repair         # create missing records
```

Purging a site that shares is refused too: release the site that should not own the
application first, then purge it.

## Guard

`CoolifyAppGuard` is asked in `CoolifyClient::request()`, the only method that sends HTTP
to the Coolify API. It throws `SharedApplicationException` (423) before anything is sent:

- a client acting for a site (`CoolifyApplicationService::forSite()`, `forConnection($c, $site)`,
  `actingFor()`): refused for a pooled or sharing site, reads included;
- any other client: a write to an application that is a pool, or that two sites hold;
- a write path the guard does not know: refused. A new endpoint is added to
  `assertRequest()` first.

Services that change Plane, DNS or a database before their first Coolify call ask
`assertSite()` at the top as well. New code that does the same must too; the client would
still stop the Coolify call, but after the local change. `CoreThemeHealer` skips such sites
silently. A Coolify webhook for an application with two holders matches neither.

Host scripts work past the client, so they run `php artisan ops:app-guard <site|uuid>`
(exit 0 only for a site with its own application) before the first change:
`retire-site.sh`, `switch-site-channel.sh`, `move-site-db.sh`, `move-site-redis.sh`,
`fleet-db-rollout.sh`, `release.sh`, `to-dockerimage.sh`. Deploy Plane before copying
them to the server: without the command they refuse every site.

Not guarded: `deamon-image/tag-images.sh` (cron) writes Coolify settings and labels of
every Deamon application by image name, a pool included. Decide what a pool needs there
before the first pool is created. Someone working in Coolify itself is not guarded either.

`tests/Feature/AppInstances` holds the lists: every client method, every service path,
every file that sends HTTP, every host script.

## Runtime

`SiteRuntimes::for($site)` returns a `SiteRuntime`: provision, bind domains, write
settings, suspend, resume, delete, move.

- `DedicatedRuntime` forwards to the existing services. Controllers and jobs still call
  those services directly; moving them over is a later stage.
- `PoolRuntime` builds the tenant record the operation should lead to and then throws
  "does not exist yet". `move` throws for both.

## Tenant record (contract v1)

`TenantRecordBuilder::preview()` builds a record, `issue()` also claims the next revision
under a row lock. `{version, slug, revision, state, hosts, limits, env}`:

- `slug`: `^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$`. Plane allows longer slugs; such a site
  has no record.
- `hosts`: what Plane would bind to the site's own application, primary first. Lower case,
  no wildcard, on no other site (archived included).
- `state`: active, readonly, maintenance or suspended; from the site status unless given.
- `limits`: `ops.pool.limits`.
- `env`: `APP_URL`, `DEAMON_SITE_HOST`, `APP_KEY`, `CONTROL_PLANE_AGENT_SECRET`, `DB_*`,
  `REDIS_*`, plus extra settings. The site must be on the shared MySQL and Redis. Keys the
  pool owns (`DEAMON_TENANCY`, `PATH`, `LD_*`, `PHP_*`, the cache paths…), line breaks and
  NUL are refused.

The record holds secrets in clear text. `toJson()` is only for the transport; logs and
audit rows use `summary()`. It cannot be serialized, so it cannot travel in a queue job.
Exceptions name keys and hosts, never values.
