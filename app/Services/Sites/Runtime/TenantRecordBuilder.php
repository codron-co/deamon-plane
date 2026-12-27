<?php

namespace App\Services\Sites\Runtime;

use App\Enums\TenantState;
use App\Models\Site;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Coolify\CoolifyAppEnvSync;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Databases\SiteDatabasePlacement;
use App\Services\Databases\SiteRedisPlacement;
use Illuminate\Support\Facades\DB;

/**
 * A site's tenant record for a shared pool, checked against contract v1
 * (docs/modules/app-instances.md). A record that breaks a rule is never returned:
 * the pool would refuse it and the site would keep an old one unnoticed.
 */
class TenantRecordBuilder
{
    private const SLUG = '/\A[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?\z/';

    private const HOST = '/\A(?=.{4,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\z/';

    private const ENV_KEY = '/\A[A-Z][A-Z0-9_]*\z/';

    /** The pool decides these; a record that carries one is refused. */
    private const POOL_KEYS = [
        'DEAMON_TENANCY', 'DEAMON_TENANT', 'LARAVEL_STORAGE_PATH', 'APP_CONFIG_CACHE', 'APP_ROUTES_CACHE',
        'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE', 'APP_EVENTS_CACHE', 'VIEW_COMPILED_PATH', 'PATH',
    ];

    private const POOL_KEY_PREFIXES = ['LD_', 'PHP_'];

    /** Without one of these the CMS starts broken or in the wrong place. */
    private const REQUIRED = [
        'APP_KEY', 'CONTROL_PLANE_AGENT_SECRET', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'REDIS_HOST', 'REDIS_USERNAME', 'REDIS_PASSWORD', 'REDIS_PREFIX',
    ];

    /**
     * The record as it would be sent next. Claims no revision.
     *
     * @param  array<string, string>  $settings  extra site env; may not replace a key Plane sets
     *
     * @throws TenantRecordException
     */
    public function preview(Site $site, ?TenantState $state = null, #[\SensitiveParameter] array $settings = []): TenantRecord
    {
        $revision = (int) Site::withTrashed()->toBase()->where('id', $site->getKey())->value('tenant_revision');

        return $this->build($site, $revision + 1, $state, $settings);
    }

    /**
     * The record to send, with a revision no other record of this site has. The row
     * lock makes a later issue() always see, and pass, the earlier number. A site
     * without a valid record uses up none.
     *
     * @param  array<string, string>  $settings
     *
     * @throws TenantRecordException
     */
    public function issue(Site $site, ?TenantState $state = null, #[\SensitiveParameter] array $settings = []): TenantRecord
    {
        return DB::transaction(function () use ($site, $state, $settings): TenantRecord {
            $locked = Site::withTrashed()->lockForUpdate()->findOrFail($site->getKey());
            $revision = (int) $locked->getAttribute('tenant_revision') + 1;
            $record = $this->build($locked, $revision, $state, $settings);

            Site::withTrashed()->toBase()->where('id', $locked->getKey())->update(['tenant_revision' => $revision]);

            return $record;
        });
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function build(Site $site, int $revision, ?TenantState $state, #[\SensitiveParameter] array $settings): TenantRecord
    {
        $slug = (string) $site->slug;
        $problems = preg_match(self::SLUG, $slug) === 1 ? [] : [(string) __('sites.runtime.problems.slug')];

        $hosts = $this->hosts($site);
        $limits = $this->limits();
        $env = $this->env($site, $hosts[0] ?? '');

        array_push(
            $problems,
            ...$this->hostProblems($site, $hosts),
            ...$this->placementProblems($site),
            ...$this->envProblems($env, $settings),
        );

        if (min($limits) < 1) {
            $problems[] = (string) __('sites.runtime.problems.limits');
        }

        if ($problems !== []) {
            throw new TenantRecordException($slug, $problems);
        }

        return new TenantRecord($slug, $revision, $state ?? TenantState::fromSiteStatus($site->status), $hosts, $limits, $env + $settings);
    }

    /**
     * The hosts Plane would bind to the site's own application, primary first.
     *
     * @return list<string>
     */
    private function hosts(Site $site): array
    {
        $hosts = array_map(static fn (string $host): string => strtolower(trim($host)), explode(',', $site->coolifyDomainBinding()));

        return array_values(array_unique(array_filter($hosts, static fn (string $host): bool => $host !== '')));
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    private function hostProblems(Site $site, array $hosts): array
    {
        if ($hosts === []) {
            return [(string) __('sites.runtime.problems.no_host')];
        }

        $problems = [];
        foreach ($hosts as $host) {
            if (preg_match(self::HOST, $host) !== 1) {
                $problems[] = (string) __('sites.runtime.problems.host', ['host' => $host]);
            }
        }

        // Archived sites keep their hosts until purge. Compared in PHP: an older row may
        // hold a scheme or upper case, and a site without domain rows serves www too.
        foreach (Site::withTrashed()->whereKeyNot($site->getKey())->with('domains')->lazyById(200) as $other) {
            $taken = [
                ...$other->operatorHosts(),
                CloudflareHostname::host((string) $other->primary_domain),
                CloudflareHostname::host((string) $other->temporary_domain),
                ...$other->domains->pluck('domain')->map(static fn (mixed $domain): string => CloudflareHostname::host((string) $domain))->all(),
            ];
            foreach (array_intersect($hosts, $taken) as $host) {
                $problems[] = (string) __('sites.runtime.problems.host_taken', ['host' => $host, 'site' => $other->name]);
            }
        }

        return $problems;
    }

    /**
     * A site on the MySQL / Redis inside its own compose stack has nothing a pool can reach.
     *
     * @return list<string>
     */
    private function placementProblems(Site $site): array
    {
        return array_values(array_filter([
            $site->usesSharedDatabase() ? null : (string) __('sites.runtime.problems.local_database'),
            $site->usesSharedRedis() ? null : (string) __('sites.runtime.problems.local_redis'),
        ]));
    }

    /**
     * Only what differs per site and is needed before its database can be read.
     *
     * @return array<string, string>
     */
    private function env(Site $site, string $primaryHost): array
    {
        return CoolifyApplicationService::imageUrlEnv($primaryHost)
            + [
                'APP_KEY' => (string) $site->app_key_encrypted,
                'CONTROL_PLANE_AGENT_SECRET' => (string) $site->agent_secret_encrypted,
                'DB_PASSWORD' => (string) $site->db_password_encrypted,
            ]
            + SiteDatabasePlacement::envFor($site)
            + SiteRedisPlacement::envFor($site);
    }

    /**
     * @param  array<string, string>  $env
     * @param  array<array-key, mixed>  $settings
     * @return list<string>
     */
    private function envProblems(#[\SensitiveParameter] array $env, #[\SensitiveParameter] array $settings): array
    {
        $problems = [];

        foreach (self::REQUIRED as $key) {
            if (CoolifyAppEnvSync::isPlaceholder($env[$key] ?? '')) {
                $problems[] = (string) __('sites.runtime.problems.env_missing', ['key' => $key]);
            }
        }

        foreach (array_keys(array_intersect_key($settings, $env)) as $key) {
            $problems[] = (string) __('sites.runtime.problems.env_owned', ['key' => $key]);
        }

        foreach ([...$env, ...$settings] as $key => $value) {
            $key = (string) $key;
            if (preg_match(self::ENV_KEY, $key) !== 1) {
                // The name itself is input here and may be a pasted value.
                $problems[] = (string) __('sites.runtime.problems.env_key');
            } elseif ($this->belongsToPool($key)) {
                $problems[] = (string) __('sites.runtime.problems.env_pool', ['key' => $key]);
            } elseif (! is_string($value) || preg_match('/[\r\n\0]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
                $problems[] = (string) __('sites.runtime.problems.env_value', ['key' => $key]);
            }
        }

        return $problems;
    }

    private function belongsToPool(string $key): bool
    {
        if (in_array($key, self::POOL_KEYS, true)) {
            return true;
        }

        foreach (self::POOL_KEY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{web_children: int, ops_children: int, memory_mb: int}
     */
    private function limits(): array
    {
        return [
            'web_children' => (int) config('ops.pool.limits.web_children', 4),
            'ops_children' => (int) config('ops.pool.limits.ops_children', 2),
            'memory_mb' => (int) config('ops.pool.limits.memory_mb', 256),
        ];
    }
}
