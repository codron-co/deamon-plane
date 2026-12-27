# App instances: own application or shared pool

Where a site runs. Today every site has its own Coolify application (`dedicated`). A
`pool` is one application that serves many sites. This is stage 1: records, the guard and
the tenant record. Nothing is sent to a pool yet and no screen offers one.

## Tables

`app_instances`: `kind` (dedicated, pool), `name`, `channel`, `coolify_uuid` (unique),
`conflict_uuid`, `status` (pending, active, conflict). `sites.app_instance_id` points at
it (delete is restricted). `tenant_revisions`: `slug`, `revision`, the last record number per
pool slug.

- Code keeps reading `sites.coolify_app_uuid`. `SiteAppOwnership` mirrors it onto the
  site's own row in the same transaction as every site save.
- One application, one site: a uuid another site holds (archived sites count, their
  application runs until purge) or a pool owns is refused on save, `saveQuietly()`
  included. The unique index stops two saves racing. Raw `DB::table('sites')` writes skip
  this; do not write `coolify_app_uuid` that way.
- A pooled site has no `coolify_app_uuid`, and its slug fits the pool (32 characters, lower
  case letters, digits, dashes). A site with a longer slug stays in its own container:
  saving it onto a pool, or giving a pooled site such a slug, is refused.

Sites that shared a uuid before the migration keep their rows. Both get status `conflict`
and stay off Coolify until one lets go:

```
php artisan ops:app-instances                  # pools, shared uuids, records that differ from their site, missing records; exit 1 when something is wrong
php artisan ops:app-instances --release=<slug> # take this site off the shared application (Plane row only)
php artisan ops:app-instances --repair         # make every record say what its site's row says
```

`DRIFT <slug> site=<uuid> record=<uuid>` is a site row changed past the model (raw SQL, a
restored table). `sites.coolify_app_uuid` is what the code uses, so `--repair` corrects the
record, in one transaction: records first let go of uuids that are no longer theirs, then
every site claims its own. It never takes a uuid from a pool (`CONFLICT` stays) and does not
change a site row; a pooled site that has a uuid stays in the list until that is cleared.

Purging a site that shares is refused too: release the site that should not own the
application first, then purge it.

## Guard

`CoolifyAppGuard` is asked in `CoolifyClient::request()`, the only method that sends HTTP
to the Coolify API. It throws `SharedApplicationException` (423) before anything is sent:

- a client acting for a site (`CoolifyApplicationService::forSite()`, `forConnection($c, $site)`,
  `actingFor()`): refused for a pooled or sharing site, reads included;
- any other client: a write to an application that is a pool, or that two sites hold;
- a cancel, unless the deployment's owner is proven: Plane has a row for it, or the caller
  passes the application uuid Coolify gave. For a client acting for a site that owner must be
  the site itself. A matching application name proves nothing; `OpsCoolifyDeployQueue` uses
  it only to choose whose deployment list to ask Coolify for;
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
them to the server, and put the older scripts back when Plane is rolled back to a version
without the command.

`APP_GUARD=refused` is Plane's answer; anything else (container restarting, database down,
command missing) is no answer. `release.sh` leaves out only refused applications, names them
in one alert and in its last message, and asks again for about 5 minutes when there is no
answer; then it stops with exit 1 before the first site. `fleet-db-rollout.sh` does the same
but starts nothing when one application is refused. The scripts for one site stop in both
cases and say which it was.

Not guarded, on purpose: `deamon-image/tag-images.sh` (cron) writes Coolify settings and
labels of every Deamon application by image name, a pool included. What it enforces is what a
pool application needs too: auto-deploy off, labels not read-only, the image's own
HEALTHCHECK, Traefik retry and fast dial. It deploys nothing; a change applies on the next
deploy. Someone working in Coolify itself is not guarded either.

Before copying a script to the server, diff the server's copy with the repo
(`diff <(ssh coolify cat /opt/deamon-image/release.sh) tools/ops/deamon-image/release.sh`).
A line only the server has goes into the repo first; copying over it would delete it.

`tests/Feature/AppInstances` holds the lists: every client method, every service path,
every file that sends HTTP, every host script. `HostScriptRunTest` runs the scripts with a
fake `docker`.

## Runtime

`SiteRuntimes::for($site)` returns a `SiteRuntime`: provision, bind domains, write
settings, suspend, resume, delete, move.

- `DedicatedRuntime` forwards to the existing services. Controllers and jobs still call
  those services directly; moving them over is a later stage.
- `PoolRuntime` builds the tenant record the operation should lead to and then throws
  "does not exist yet". `move` throws for both.

## Tenant record (contract v1.1)

`TenantRecordBuilder::preview()` builds a record, `issue()` also claims the next revision
under a row lock. The counter belongs to the slug, not to the site: a pool takes a slug back
only with a larger number, so `tenant_revisions` outlives the site row and a slug change.
Never empty that table; rolling the migration back loses it. `{version, slug, revision, state, hosts, limits, env}`:

- `slug`: `^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$`. Plane allows longer slugs; such a site
  has no record.
- `hosts`: what Plane would bind to the site's own application, primary first. Lower case,
  no wildcard, on no other site (archived included).
- `state`: active, readonly, maintenance or suspended; from the site status unless given.
- `limits`: `ops.pool.limits`; `web_children` 1-16, `ops_children` 1-8, `memory_mb` 64-1024.
- `env`: `APP_URL`, `DEAMON_SITE_HOST`, `APP_KEY`, `CONTROL_PLANE_AGENT_SECRET`, `DB_*`,
  `REDIS_*`, plus extra settings. The site must be on the shared MySQL and Redis. Keys the
  pool owns (`DEAMON_TENANCY`, `PATH`, `LD_*`, `PHP_*`, the cache paths…), keys that are one
  value for the whole pool (`DEAMON_CHANNEL`, `CONTROL_PLANE_HOST_ALLOWLIST` and the drivers:
  `DB_CONNECTION`, `REDIS_CLIENT`, `QUEUE_CONNECTION`, `QUEUE_FAILED_DRIVER`, `CACHE_STORE`,
  `SESSION_DRIVER`, `BROADCAST_CONNECTION`, `FILESYSTEM_DISK`, `MAIL_MAILER`, `LOG_CHANNEL`),
  `DB_URL` and `REDIS_URL` (Laravel lets them override `DB_*` and `REDIS_*`),
  line breaks and NUL are refused. `REQUIRED` in the builder lists what may not be empty.

Removing a tenant is its own short record, `{version, slug, revision, state: "removed"}`
(`previewRemoval()`, `issueRemoval($slug)`). It needs only the slug, so a site with missing
secrets, or one whose row is gone, can still be removed. A pooled site that changes its slug
leaves the old slug's tenant behind; sending its removal belongs to the transport stage.

The record holds secrets in clear text. `toJson()` is only for the transport; logs and
audit rows use `summary()`. The values are not a property of the object, so `dump()`, `dd()`
and `var_export()` do not show them. It cannot be serialized, so it cannot travel in a queue job.
Exceptions name keys and hosts, never values.
