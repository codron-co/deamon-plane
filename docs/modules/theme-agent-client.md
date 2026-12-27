# Theme agent client

Task 12. Plane asks each CMS instance to git-install a catalog theme. CMS Task 11 (**Deamon v1.2.7** — theme git install) owns the installer in `codron-co/deamon`. This repo only has the signed HTTP client.

SoT: CMS `docs/modules/control-plane-agent.md` (Sürüm 1.2.7). Constants: `ControlPlaneAgentContract::CMS_VERSION` = `1.2.7` (comment: “Theme git install (CMS 1.2.7+)”). HMAC and `clone_token` unchanged from the v1.2.5 lock.

## HMAC (same as health)

Canonical string: `{timestamp}.{nonce}.{rawBody}`. GET body is empty `""`. POST signs the **compact JSON bytes** sent (`ControlPlaneAgentContract::encodeJson` — no pretty-print). HMAC-SHA256 lowercase hex, no `sha256=` prefix.

Headers: `X-Deamon-Timestamp` / `X-Deamon-Nonce` / `X-Deamon-Signature`. Never `X-Control-Plane-*`.

## Endpoints (CMS v1.2.7)

Base: `/internal/control/v1`

| Method | Path | Body |
|--------|------|------|
| GET | `/health` | empty |
| GET | `/themes` | empty |
| POST | `/themes/install` | `{theme_id, repo, ref, source:"git", sha?, clone_token?}` |
| POST | `/themes/update` | same as install |
| POST | `/themes/activate` | `{theme_id}` |
| POST | `/themes/remove` | `{theme_id}` — CMS **1.2.38+**; deletes package, git copy and DB row. 409 `theme_active` / `theme_protected` |
| POST | `/themes/data-install` | `{theme_id, only_if_missing?}` — CMS **1.2.14+**; `only_if_missing` (the CMS that reports `theme_data` in health) keeps a package that is already there |
| POST | `/themes/sync` | `{action:sync_all\|capability, mode:merge\|overwrite\|reset, theme_id?, capability_id?, preserve?}` — Plane sends `merge` (Sync now) or `overwrite` (confirmed Overwrite), never `reset` |
| POST | `/themes/sync-rollback` | `{task_id}` — restores the rows that sync task changed |

Install does **not** activate or data-sync. Assign flow is three separate calls: install → (optional) activate → (optional) sync.

## Data package (CMS 1.2.14+)

CMS theme sync reads `storage/app/theme-data/{theme_id}/sync.json`. SoT repos keep theme files under `theme/` and the data package (`sync.json` + `data/`) at the repo root, so CMS < 1.2.14 published only the theme subtree and every sync failed with `Bu tema için sync.json tanımlı değil.`

- CMS 1.2.14 `install` / `update` now install the data package themselves — no extra Plane call needed for new rollouts.
- `POST /themes/sync` preflights the data root and returns `422 data_package_missing` instead of queueing a doomed task.
- `ThemeRolloutService` retries once on that code: `POST /themes/data-install` (audited as `theme.data_installed` / `theme.data_install_failed`), then re-sends the sync. Sites installed by an older agent recover without SSH. Both **Assign** (install + sync) and **Sync now** take this path.
- A sync that succeeds — including one that only succeeded after the repair — clears `last_error` and lifts the installation out of `error`, so a healed site stops reporting the fixed failure.
- If the repair itself fails (404 on a CMS older than 1.2.14, pruned clone), the **original** sync error is surfaced, not the repair's; the repair failure stays in the audit log. Fix by upgrading the CMS or re-running **Update to latest**.

`repo` on the wire stays `owner/repo` (`ControlPlaneAgentContract::installBody`). CMS **v1.2.7** accepts any github.com owner when `source=git`:

- `owner/name`
- `https://github.com/owner/name`
- `https://github.com/owner/name.git`

Owner/name = `[A-Za-z0-9_.-]+`, no `..`. ZIP / ssh / `file://` / `http://` / non-github hosts → 422 `unsupported_source`. Old `deamon-themes/premium-*` and `deamon-themes/deamon-theme-*` still valid. Repo **name** no longer must match `theme_id` (`theme.json` id still must). `default` cannot install/update (`system_theme`). Plane refuses `theme_id=default` before calling.

Plane remains the trust boundary: only connected/selected catalog rows are assigned. Coolify `GET /github-apps` is still a different object. ZIP stays out of Plane.

`clone_token` is a short-lived GitHub App **installation** token minted for the theme’s `theme_git_connections.installation_id`, limited to the theme’s repo (`repositories`) and `contents: read` (`permissions`). A PAT (`github_settings.token` leftover or `theme_git_connections.token`) is **never** sent to the site. Token is not written to logs, audit `after`, or Blade.

CMS `auto_update` is always `false` in agent JSON. Opt-in lives on Plane `site_theme_installations`.

## Errors (safe messages only)

| HTTP | `error` |
|------|---------|
| 404 (no JSON) | Secret missing — routes not registered |
| 401 | `unauthorized` |
| 404 | `theme_not_found` |
| 409 | `theme_active` / `theme_protected` (remove) |
| 409 | `theme_sync_locked` + `retryable: true` (install, update, activate, data-install, sync, sync-rollback; CMS PR #126) — see below |
| 422 | `unsupported_source` / `path_traversal` / `system_theme` / `validation_failed` |
| 502 | `git_failed` |

## Plane UI

Site → **Themes** tab: assign (confirm modal when activating), Update to latest, Sync now (merge), Overwrite (danger confirm), Roll back sync (when `last_sync_task_id` is set), Roll back theme (when `previous_pinned_sha` is set), Activate, auto-update toggle (default **off**).

Theme file customizations (CMS 1.2.32+): update keeps files the site edited (admin file editor) and answers `customizations: {kept, conflicts}`. Plane stores it on `site_theme_installations.customized_files` and the Themes tab lists conflicts (files both sides changed; the site version stayed, the theme change was not applied). On an older or unknown CMS the Update confirm turns into a danger warning that site-edited theme files get overwritten. Files rollback (previous SHA) goes through the same update, so it keeps them too.

Update sends the catalog `latest_sha`; the installation `pinned_sha` is only a fallback. Before this, update re-sent the pin, so auto-update and Update to latest re-installed the first commit forever.

Allowlist/public/private enforced in `ThemeVisibilityGate`.

### A theme the site lost is sent again, not parked as an error

A site whose theme files are gone (volume reset, fresh DB, re-created app) answers `theme_not_found` to update, activate, sync and files rollback. `ThemeRolloutService::healMissing` wraps those four calls: on `theme_not_found` it sends the theme through `/themes/install` (pinned SHA) and retries the call once. Audit `theme.reinstalled_missing` / `theme.reinstall_missing_failed`; a failed install surfaces its own error, not the original 404. The system theme is never re-sent.

### A locked site is retried, not parked as an error (`theme_sync_locked`)

While another theme sync or cleanup holds a site's lock, the CMS answers `409 {"ok":false,"error":"theme_sync_locked","retryable":true,"message":"…"}` and changes nothing. `ThemeAgentResult::fromCmsError` reads it as `errorCode = theme_sync_locked`, `retryable = true`, `isSyncLocked()`, message `agent.theme.sync_locked` (Plane's own, actionable).

- `ThemeRolloutService` (install, update, activate, sync, the data-install repair inside sync, files rollback, sync rollback) writes audit `theme.sync_locked` (`after.operation` = install / update / activate / sync / rollback_files / rollback_sync; shown by MCP `list_site_activity`) and throws `ThemeSyncLockedException` (a `ThemeRolloutException`). The installation row is **not** set to `error` and a deferred sync keeps `pending_sync_after_deploy`. A locked data-install repair writes no `theme.data_install_failed`.
- Queued jobs (`ThemeInstallJob` incl. assign and reinstall, `ThemeUpdateJob` incl. Update to latest, webhook auto-update and `update_theme_fleet`, `ThemeSyncAfterDeployJob`, `ThemeRollbackJob`) catch it and `release(60)` (`RetriesThemeSyncLock`; `ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS` / `THEME_SYNC_LOCK_MAX_RETRIES` = 60 s / 10). Settings: `$tries = 11`, `$maxExceptions = 1`, `$failOnTimeout = true`, `$uniqueFor = 2400` (worst case 11 × 120 s + 10 × 60 s ≈ 1920 s; the released job keeps its unique lock).
- Lock deferrals are counted in the cache (`theme-sync-lock-retries:<uniqueId>`). An attempt the lock did not cause (worker killed mid-run, reservation expired) fails the job at once, as the old `$tries = 1` did, instead of silently running again.
- An install resumes where it stopped: the installed SHA is saved on the row right after `/themes/install`, and the finished steps (`install`, `activate`) are kept in the cache (`theme-install-progress:<installation id>`, cleared by a new assign / reinstall and when the install ends). A retry after `install OK, activate OK, sync 409` only sends the sync; `theme.activated` is written once.
- A non-lock activation failure inside an install now parks the row in `error` with `theme.activate_failed` (before: stuck in `installing` with `theme.install_succeeded`).
- After the 10th retry the row goes to `error` with `agent.theme.sync_locked_exhausted`, naming the step ("… işlem yapılamadı (içerik senkronu, 11 deneme)…"), and the audit of that step (`theme.install_failed` / `update_failed` / `activate_failed` / `sync_failed` / `files_rollback_failed` / `sync_rollback_failed`).
- While an install or update job of an installation is queued, running or waiting (row `pending` / `installing` / `updating` **and** its unique job lock held), a new assign or reinstall is refused with `sites.theme_flash.job_busy` and writes no audit (the unique job would have dropped it). A row left in those states with no job behind it does not block.
- Synchronous calls (panel Sync now / Activate / Roll back, MCP `sync_theme_content`, `activate_theme`, `rollback_theme_*`) return the lock message as the error; the operator runs it again a minute later.
- The storefront guard: when the automatic rollback after a 5xx smoke result meets the lock, `ThemeRollbackJob` is queued (60 s delay, same limit) and the row says `smoke_rolled_back_queued`; audit `theme.smoke_failed.rolled_back = queued`.
- `ThemeRollbackJob` carries the state it was decided on (files: the broken `pinned_sha` and the target `previous_pinned_sha`; sync: the `last_sync_task_id` to undo). If the row changed before it runs (a newer update or sync), it does nothing and writes `theme.rollback_skipped_stale`, so a healthy newer change is never undone.
- While a rollback is pending (its unique lock held), update (panel, MCP `update_theme`, fleet), sync, assign and reinstall are refused with `sites.theme_flash.rollback_pending`; webhook auto-update skips the site.
- Assign / reinstall probe the install, update and rollback unique locks whatever the row status says (a queued update on an `active` row also blocks). A row in `installing` / `updating` that no attempt touched for `max(300 s, 2 × retry_after)` has no live job: its install / update locks are force-released and audited `theme.job_lock_released_stale` (each attempt `touch()`es the row). `ThemeInstallJob::failed()` also drops the install progress.
- `update_theme_fleet` (`dry_run: false`) reports each site `status: queued | will_retry | failed`; `will_retry` = the row is mid-update and its latest theme audit is `theme.sync_locked` with `operation = update`. On an async queue the job has not run when the tool answers, so the first run shows `queued`; `will_retry` shows from the next run (and in `list_site_activity`).

### Send to site again and Remove

Each row on the Themes tab has **Siteye yeniden gönder** (`POST /sites/{site}/themes/{installation}/reinstall`, `ThemeInstallJob`, re-activates when the row is active, no content sync) and, for an inactive row, **Kaldır** (`DELETE /sites/{site}/themes/{installation}`). Remove refuses the system theme and the theme the last health reports as active (no call to the site). Outcomes: `removed` (site deleted it), `already_gone` (`theme_not_found`), `plane_only` (CMS older than 1.2.38 answers a bare 404: only the Plane row goes and the flash says the files stayed). Any other refusal keeps the row. Audit `theme.removed` with the outcome, `theme.remove_failed`.

Agent errors reach the operator through `lang/{tr,en}/agent.php` (`ThemeAgentResult`, `AdminAgentResult`, health), so the Turkish panel no longer shows English strings.

## Out of scope

CMS controllers, ZIP in Plane, Coolify SSH/exec, copying PHP onto volumes.
