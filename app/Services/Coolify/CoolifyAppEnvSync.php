<?php

namespace App\Services\Coolify;

use App\Enums\Channel;
use App\Enums\CoolifyEnvKind;
use App\Models\CoolifyEnvDefault;
use App\Models\Site;
use App\Services\Coolify\Dto\CoolifyEnvironmentVariable;
use App\Services\Coolify\EnvCatalog\CoolifyEnvCatalogException;
use App\Services\Coolify\EnvCatalog\CoolifyEnvCatalogSync;
use App\Services\Coolify\EnvCatalog\DeamonRepo;
use App\Services\Databases\SiteDatabasePlacement;
use App\Services\Databases\SiteRedisPlacement;
use App\Services\Sites\ChannelEnvironmentMap;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CoolifyAppEnvSync
{
    /**
     * Coolify-owned inject keys — never written by Plane and never pruned.
     *
     * @var list<string>
     */
    public const PROTECTED_PREFIXES = [
        'SERVICE_',
        'COOLIFY_',
    ];

    /**
     * Exact Coolify inject keys that do not share a prefix above.
     *
     * @var list<string>
     */
    public const PROTECTED_KEYS = [
        'SOURCE_COMMIT',
        'APP_URL',
        'DEAMON_SITE_HOST',
    ];

    /**
     * Site bootstrap env (ADR-12): what the CMS needs before it can reach its
     * database and trust Plane. Plane writes these but never prunes them, so a
     * catalog line dropped or renamed in the CMS must not turn into a fleet-wide
     * deletion of the database password or the agent secret.
     *
     * `MYSQL_ROOT_PASSWORD` is not one any more: since CMS 1.2.86 a site has no
     * MySQL container of its own (shared deamon-db-mysql), nothing reads it, and a
     * catalog without the line lets the next sync prune it like any other leftover.
     * Plane's copy (`sites.mysql_root_password_encrypted`) is captured first and kept.
     *
     * @var list<string>
     */
    public const BOOTSTRAP_KEYS = [
        'APP_KEY',
        'DB_PASSWORD',
        'CONTROL_PLANE_AGENT_SECRET',
        'CONTROL_PLANE_HOST_ALLOWLIST',
        'DEAMON_CHANNEL',
        // Database placement (SiteDatabasePlacement, written by sync() for shared-DB
        // sites): pruning them would point a moved site back at its old local MySQL.
        'DB_HOST',
        'DB_PORT',
        'DB_DATABASE',
        'DB_USERNAME',
        // Redis placement (SiteRedisPlacement, written by sync() for shared-Redis sites):
        // pruning them would send a moved site back to its old local Redis, or log it
        // into the shared server with the wrong user.
        'REDIS_HOST',
        'REDIS_PORT',
        'REDIS_USERNAME',
        'REDIS_PASSWORD',
        'REDIS_DB',
        'REDIS_CACHE_DB',
        'REDIS_PREFIX',
    ];

    /**
     * MySQL passwords Plane keeps an encrypted copy of on the site row. The database is
     * initialised with them once; a fresh value afterwards locks the app out of its
     * own database (cukurovaprofil.com, 2026-09-15: the env rows were recreated blank,
     * new passwords were generated and the site stayed down).
     *
     * `MYSQL_ROOT_PASSWORD` is legacy (the site's own MySQL, CMS < 1.2.86): its copy is
     * still captured while Coolify has the key and restored only for a catalog that
     * still lists it. It is never required (REQUIRED_DB_SECRETS).
     *
     * @var array<string, string> env key => sites column
     */
    public const DB_SECRET_COLUMNS = [
        'DB_PASSWORD' => 'db_password_encrypted',
        'MYSQL_ROOT_PASSWORD' => 'mysql_root_password_encrypted',
    ];

    /**
     * The database secrets every site needs a Plane copy of (the shared MySQL user
     * is created with it).
     *
     * @var list<string>
     */
    public const REQUIRED_DB_SECRETS = ['DB_PASSWORD'];

    /**
     * Align Coolify application env with the catalog for this site's git channel
     * (synced from the CMS `.env.production.example` on that branch).
     * Upserts catalog keys, then deletes leftovers that are no longer in the catalog
     * (except Coolify-managed injects; never on a Docker Image app, see prune()). Never logs values. Generated secrets that
     * already have a real value are left alone (MySQL volume may already be initialized).
     *
     * @return list<string> keys written or deleted (never values)
     */
    public function sync(Site $site, CoolifyApplicationService $coolify, ?Channel $channel = null): array
    {
        app(CoolifyAppGuard::class)->assertSite($site);

        $uuid = trim((string) $site->coolify_app_uuid);
        if ($uuid === '') {
            return [];
        }

        $channel ??= $this->channelFor($site);
        $defaults = $this->catalog($channel);
        if ($defaults->isEmpty()) {
            return [];
        }

        $existingVars = $coolify->listEnvs($uuid);
        $existing = $this->existingMap($existingVars);
        $this->captureDbSecrets($site, $existing);
        $desired = [];

        foreach ($defaults as $row) {
            if (! $row instanceof CoolifyEnvDefault || $row->kind === CoolifyEnvKind::Skip) {
                continue;
            }

            $current = $existing[$row->key] ?? null;
            $next = $this->resolveValue($site, $row, $current);
            if ($next === null || $next === $current) {
                continue;
            }

            $desired[$row->key] = $next;
        }

        // Not catalog rows: the CMS compose defaults DB_* to its own `mysql` service.
        // A site on a shared server gets them from Plane on every sync, so a deleted
        // or edited value cannot point it back at the old local database.
        if ($site->usesSharedDatabase()) {
            foreach (SiteDatabasePlacement::envFor($site) as $key => $value) {
                if (($existing[$key] ?? null) !== $value) {
                    $desired[$key] = $value;
                }
            }
        }

        // Same for REDIS_*: the compose defaults are the site's own `redis` service.
        if ($site->usesSharedRedis()) {
            $redisEnv = SiteRedisPlacement::envFor($site);
            if ($redisEnv['REDIS_PASSWORD'] === '') {
                // A blank password would lock the site out of the shared server.
                unset($redisEnv['REDIS_PASSWORD']);
                Log::error('coolify.env_redis_password_missing', ['site_id' => $site->id, 'site_slug' => $site->slug]);
            }
            foreach ($redisEnv as $key => $value) {
                if (($existing[$key] ?? null) !== $value) {
                    $desired[$key] = $value;
                }
            }
        }

        $written = [];
        if ($desired !== []) {
            $written = array_keys($desired);
            $coolify->updateEnvs($uuid, $desired);
        }

        $deleted = $this->prune($site, $coolify, $uuid, $defaults, $existingVars);

        $touched = array_values(array_unique([...$written, ...$deleted]));

        if ($touched !== []) {
            Log::info('coolify.env_synced', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'channel' => $channel->value,
                'keys' => $written,
                'deleted' => $deleted,
            ]);
        }

        return $touched;
    }

    public function channelFor(Site $site): Channel
    {
        return $this->channel($site);
    }

    /**
     * Catalog rows for a channel. An empty catalog (fresh Plane, never synced) is fetched
     * on demand when GitHub credentials exist; failures are recorded on the source row.
     *
     * @return Collection<int, CoolifyEnvDefault>
     */
    public function catalog(Channel $channel): Collection
    {
        $rows = CoolifyEnvDefault::query()->forChannel($channel)->get();
        if ($rows->isNotEmpty() || ! DeamonRepo::hasCredentials()) {
            return $rows;
        }

        try {
            app(CoolifyEnvCatalogSync::class)->sync($channel);
        } catch (CoolifyEnvCatalogException) {
            return $rows;
        }

        return CoolifyEnvDefault::query()->forChannel($channel)->get();
    }

    public static function isProtectedKey(string $key): bool
    {
        if (in_array($key, self::PROTECTED_KEYS, true)) {
            return true;
        }

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete leftovers only on compose/dockerfile apps. Their constants
     * (QUEUE_CONNECTION, SESSION_DRIVER, DB_CONNECTION, ...) live in the CMS compose
     * file, so any env outside the catalog really is a leftover. A Docker Image app has
     * no compose file: those constants are Coolify env rows, and pruning them drops the
     * site's queue, session and cache settings (deamon-test, 2026-10-26: 20 keys lost).
     * When the build pack cannot be read nothing is deleted: a deleted env is not
     * recoverable, a leftover is harmless.
     *
     * @param  Collection<int, CoolifyEnvDefault>  $defaults
     * @param  Collection<int, mixed>  $existingVars
     * @return list<string> deleted keys
     */
    private function prune(
        Site $site,
        CoolifyApplicationService $coolify,
        string $uuid,
        Collection $defaults,
        Collection $existingVars,
    ): array {
        $catalogKeys = [];
        foreach ($defaults as $row) {
            if ($row instanceof CoolifyEnvDefault && $row->kind !== CoolifyEnvKind::Skip) {
                $catalogKeys[$row->key] = true;
            }
        }

        $candidates = [];

        foreach ($existingVars as $env) {
            if (! $env instanceof CoolifyEnvironmentVariable || $env->key === '' || $env->isPreview) {
                continue;
            }

            if (isset($catalogKeys[$env->key])
                || self::isProtectedKey($env->key)
                || in_array($env->key, self::BOOTSTRAP_KEYS, true)) {
                continue;
            }

            $candidates[] = $env;
        }

        if ($candidates === [] || ! $this->mayPrune($site, $coolify, $uuid, $candidates)) {
            return [];
        }

        $deleted = [];

        foreach ($candidates as $env) {
            $envUuid = trim((string) ($env->uuid ?? ''));
            if ($envUuid === '') {
                Log::warning('coolify.env_prune_skipped_no_uuid', [
                    'key' => $env->key,
                    'app_uuid' => $uuid,
                ]);

                continue;
            }

            $coolify->deleteEnv($uuid, $envUuid);
            $deleted[] = $env->key;
        }

        return $deleted;
    }

    /**
     * @param  list<CoolifyEnvironmentVariable>  $candidates
     */
    private function mayPrune(Site $site, CoolifyApplicationService $coolify, string $uuid, array $candidates): bool
    {
        $context = [
            'site_id' => $site->id,
            'site_slug' => $site->slug,
            'app_uuid' => $uuid,
            'keys' => array_map(static fn (CoolifyEnvironmentVariable $env): string => $env->key, $candidates),
        ];

        try {
            $app = $coolify->getApp($uuid);
        } catch (\Throwable $e) {
            Log::warning('coolify.env_prune_skipped_unknown_build_pack', $context + ['error' => $e->getMessage()]);

            return false;
        }

        if ($app->isComposePack() || $app->isDockerfilePack()) {
            return true;
        }

        Log::info(
            $app->isDockerImagePack() ? 'coolify.env_prune_skipped_dockerimage' : 'coolify.env_prune_skipped_build_pack',
            $context + ['build_pack' => $app->buildPack],
        );

        return false;
    }

    /**
     * @param  Collection<int, mixed>  $envs
     * @return array<string, string>
     */
    private function existingMap(Collection $envs): array
    {
        $map = [];

        foreach ($envs as $env) {
            if (! $env instanceof CoolifyEnvironmentVariable || $env->key === '' || $env->isPreview) {
                continue;
            }

            $map[$env->key] = (string) ($env->value() ?? '');
        }

        return $map;
    }

    private function resolveValue(Site $site, CoolifyEnvDefault $row, ?string $current): ?string
    {
        return match ($row->kind) {
            CoolifyEnvKind::Static => $this->staticValue($row, $current),
            CoolifyEnvKind::Required => $this->requiredValue($row, $current),
            CoolifyEnvKind::Generated => $this->generatedValue($site, $row, $current),
            CoolifyEnvKind::Site => $this->siteValue($site, $row, $current),
            CoolifyEnvKind::Skip => null,
        };
    }

    private function staticValue(CoolifyEnvDefault $row, ?string $current): ?string
    {
        $desired = (string) ($row->value ?? '');
        if ($desired === '' || $this->isTemplate($desired)) {
            return null;
        }

        if ($current === $desired) {
            return null;
        }

        return $desired;
    }

    private function requiredValue(CoolifyEnvDefault $row, ?string $current): ?string
    {
        if (! $this->isBlank($current)) {
            return null;
        }

        $fallback = (string) ($row->value ?? '');
        if ($fallback === '' || $this->isTemplate($fallback) || $this->isPlaceholder($fallback)) {
            return null;
        }

        return $fallback;
    }

    private function generatedValue(Site $site, CoolifyEnvDefault $row, ?string $current): ?string
    {
        if (! $this->isBlank($current) && ! $this->isPlaceholder((string) $current)) {
            return null;
        }

        $column = self::DB_SECRET_COLUMNS[$row->key] ?? null;
        if ($column === null) {
            return Str::password(40, symbols: false);
        }

        $stored = (string) ($site->getAttribute($column) ?? '');
        if ($stored !== '') {
            Log::warning('coolify.env_db_secret_restored', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'key' => $row->key,
            ]);

            return $stored;
        }

        // No copy and the site already ran: its volume holds a password we do not know.
        // A new one would only replace "missing env" with "access denied".
        if ($this->siteHasRun($site)) {
            Log::error('coolify.env_db_secret_missing', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'key' => $row->key,
            ]);

            return null;
        }

        $generated = Str::password(40, symbols: false);
        $site->forceFill([$column => $generated])->saveQuietly();

        return $generated;
    }

    /**
     * Keep Plane's copy of the MySQL passwords in step with a live Coolify env. Only an
     * empty copy is filled: a copy that disagrees with Coolify is reported, not
     * overwritten, because either side may be the one the volume was initialised with.
     *
     * @param  array<string, string>  $existing
     */
    public function captureDbSecrets(Site $site, array $existing): void
    {
        $fill = [];

        foreach (self::DB_SECRET_COLUMNS as $key => $column) {
            $live = $existing[$key] ?? '';
            if ($this->isBlank($live) || $this->isPlaceholder($live)) {
                continue;
            }

            $stored = (string) ($site->getAttribute($column) ?? '');
            if ($stored === '') {
                $fill[$column] = $live;
            } elseif ($stored !== $live) {
                Log::warning('coolify.env_db_secret_drift', [
                    'site_id' => $site->id,
                    'site_slug' => $site->slug,
                    'key' => $key,
                ]);
            }
        }

        if ($fill !== []) {
            $site->forceFill($fill)->saveQuietly();
        }
    }

    /**
     * Read the app env from Coolify and fill Plane's empty copies of the MySQL passwords.
     */
    public function captureDbSecretsFromCoolify(Site $site, CoolifyApplicationService $coolify): void
    {
        $uuid = trim((string) $site->coolify_app_uuid);
        if ($uuid !== '') {
            $this->captureDbSecrets($site, $this->existingMap($coolify->listEnvs($uuid)));
        }
    }

    private function siteHasRun(Site $site): bool
    {
        return $site->last_health_at !== null
            || $site->last_app_health_at !== null
            || $site->deployments()->exists();
    }

    private function siteValue(Site $site, CoolifyEnvDefault $row, ?string $current): ?string
    {
        $desired = $this->interpolate($site, (string) ($row->value ?? ''));
        if ($desired === null || $desired === '') {
            return null;
        }

        if ($current === $desired) {
            return null;
        }

        return $desired;
    }

    /**
     * The value the catalog expects for a site-kind row on this site, or null when unresolvable.
     */
    public function expectedSiteValue(Site $site, CoolifyEnvDefault $row): ?string
    {
        return $row->kind === CoolifyEnvKind::Site
            ? $this->interpolate($site, (string) ($row->value ?? ''))
            : null;
    }

    /**
     * `{{site.*}}` / `{{plane.*}}` tokens from the CMS example → live values.
     */
    private function interpolate(Site $site, string $template): ?string
    {
        if ($template === '' || ! str_contains($template, '{{')) {
            return $template !== '' ? $template : null;
        }

        $channel = $this->channel($site);
        $map = [
            '{{site.app_key}}' => filled($site->app_key_encrypted) ? (string) $site->app_key_encrypted : '',
            '{{site.agent_secret}}' => filled($site->agent_secret_encrypted) ? (string) $site->agent_secret_encrypted : '',
            '{{site.name}}' => (string) $site->name,
            '{{site.channel}}' => $channel->value,
            '{{site.app_env}}' => ChannelEnvironmentMap::appEnv($channel),
            '{{plane.host}}' => $this->planeHost(),
        ];

        $resolved = strtr($template, $map);

        return ($resolved === '' || str_contains($resolved, '{{')) ? null : $resolved;
    }

    private function planeHost(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    private function channel(Site $site): Channel
    {
        if ($site->desired_channel instanceof Channel) {
            return $site->desired_channel;
        }

        if ($site->channel instanceof Channel) {
            return $site->channel;
        }

        return Channel::from((string) $site->channel);
    }

    private function isBlank(?string $value): bool
    {
        return trim((string) $value) === '';
    }

    /**
     * Blank or an example placeholder (`change-me…`): not a real secret yet.
     */
    public static function isPlaceholder(?string $value): bool
    {
        $trim = strtolower(trim((string) $value));
        if ($trim === '') {
            return true;
        }

        foreach (['change-me', 'changeme', '__her_'] as $needle) {
            if (str_starts_with($trim, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isTemplate(string $value): bool
    {
        return str_contains($value, '{{');
    }
}
