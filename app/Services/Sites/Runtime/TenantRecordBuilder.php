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
use LogicException;

/**
 * A site's tenant record for a shared pool, checked against contract v1
 * (docs/modules/app-instances.md). A record that breaks a rule is never returned:
 * the pool would refuse it and the site would keep an old one unnoticed.
 */
class TenantRecordBuilder
{
    private const HOST = '/\A(?=.{4,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\z/';

    private const ENV_KEY = '/\A[A-Z][A-Z0-9_]*\z/';

    /** The pool sets these itself; a record that carries one is refused. */
    private const POOL_KEY = '/\A(DEAMON_TENAN.*|DEAMON_POOL_.*|DEAMON_ENV_ENCODED|DEAMON_THEMES_PATH|LARAVEL_STORAGE_PATH'
        .'|APP_(CONFIG|ROUTES|SERVICES|PACKAGES|EVENTS)_CACHE|APP_RUNNING_IN_CONSOLE|VIEW_COMPILED_PATH'
        .'|BOT_SHIELD_PASS_KEY|BOT_SHIELD_NGINX_BINARY|PATH|HOME|USER|TMPDIR|LD_.*|PHP_.*)\z/';

    /** One value for the whole pool, from its container: channel, Plane's hosts and the drivers. */
    private const SHARED_KEYS = [
        'DEAMON_CHANNEL', 'CONTROL_PLANE_HOST_ALLOWLIST', 'DB_CONNECTION', 'REDIS_CLIENT', 'QUEUE_CONNECTION', 'QUEUE_FAILED_DRIVER',
        'CACHE_STORE', 'SESSION_DRIVER', 'BROADCAST_CONNECTION', 'FILESYSTEM_DISK', 'MAIL_MAILER', 'LOG_CHANNEL',
    ];

    /** Laravel lets these win over DB_* and REDIS_*: a site would land on another server or user. */
    private const URL_KEYS = ['DB_URL', 'REDIS_URL'];

    /** Without one of these the pool refuses the record: a tenant would run on a neighbour's value. */
    private const REQUIRED = [
        'APP_URL', 'APP_KEY', 'CONTROL_PLANE_AGENT_SECRET', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'REDIS_HOST', 'REDIS_USERNAME', 'REDIS_PASSWORD', 'REDIS_PREFIX',
    ];

    /** Least and most of each limit. */
    private const LIMITS = ['web_children' => [1, 16], 'ops_children' => [1, 8], 'memory_mb' => [64, 1024]];

    /**
     * The record as it would be sent next. Claims no revision.
     *
     * @param  array<string, string>  $settings  extra site env; may not replace a key Plane sets
     *
     * @throws TenantRecordException
     */
    public function preview(Site $site, ?TenantState $state = null, #[\SensitiveParameter] array $settings = []): TenantRecord
    {
        return $this->build($site, $this->lastRevision((string) $site->slug) + 1, $state, $settings);
    }

    /**
     * The record to send, with a number no other record of this slug has: the row lock
     * makes a later issue() always see, and pass, the earlier one. A site without a
     * valid record uses up none.
     *
     * @param  array<string, string>  $settings
     *
     * @throws TenantRecordException
     */
    public function issue(Site $site, ?TenantState $state = null, #[\SensitiveParameter] array $settings = []): TenantRecord
    {
        return DB::transaction(function () use ($site, $state, $settings): TenantRecord {
            $locked = Site::withTrashed()->lockForUpdate()->findOrFail($site->getKey());

            return $this->build($locked, $this->nextRevision((string) $locked->slug), $state, $settings);
        });
    }

    /**
     * The tombstone as it would be sent next. Claims no revision.
     *
     * @throws TenantRecordException
     */
    public function previewRemoval(Site $site): TenantRecord
    {
        $slug = (string) $site->slug;
        $this->assertSlug($slug);

        return TenantRecord::removed($slug, $this->lastRevision($slug) + 1);
    }

    /**
     * The tombstone to send. Takes a slug, not a site: the site may be gone by then, or
     * carry another slug.
     *
     * @throws TenantRecordException
     */
    public function issueRemoval(string $slug): TenantRecord
    {
        return DB::transaction(fn (): TenantRecord => TenantRecord::removed($slug, $this->nextRevision($slug)));
    }

    private function lastRevision(string $slug): int
    {
        return (int) DB::table('tenant_revisions')->where('slug', $slug)->value('revision');
    }

    /**
     * Inside a transaction: a rollback gives the number back.
     */
    private function nextRevision(string $slug): int
    {
        $this->assertSlug($slug);

        DB::table('tenant_revisions')->insertOrIgnore(['slug' => $slug, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $revision = (int) DB::table('tenant_revisions')->where('slug', $slug)->lockForUpdate()->value('revision') + 1;
        DB::table('tenant_revisions')->where('slug', $slug)->update(['revision' => $revision, 'updated_at' => now()]);

        return $revision;
    }

    /**
     * @throws TenantRecordException
     */
    private function assertSlug(string $slug): void
    {
        if (preg_match(TenantRecord::SLUG, $slug) !== 1) {
            throw new TenantRecordException($slug, [(string) __('sites.runtime.problems.slug')]);
        }
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function build(Site $site, int $revision, ?TenantState $state, #[\SensitiveParameter] array $settings): TenantRecord
    {
        if ($state === TenantState::Removed) {
            throw new LogicException('Use issueRemoval() for a removed tenant.');
        }

        $slug = (string) $site->slug;
        $problems = preg_match(TenantRecord::SLUG, $slug) === 1 ? [] : [(string) __('sites.runtime.problems.slug')];

        $hosts = $this->hosts($site);
        $limits = $this->limits();
        $env = $this->env($site, $hosts[0] ?? '');

        array_push(
            $problems,
            ...$this->hostProblems($site, $hosts),
            ...$this->placementProblems($site),
            ...$this->envProblems($env, $settings),
        );

        foreach (self::LIMITS as $name => [$min, $max]) {
            if ($limits[$name] < $min || $limits[$name] > $max) {
                $problems[] = (string) __('sites.runtime.problems.limits', ['limit' => $name, 'min' => $min, 'max' => $max]);
            }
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
            } elseif (preg_match(self::POOL_KEY, $key) === 1) {
                $problems[] = (string) __('sites.runtime.problems.env_pool', ['key' => $key]);
            } elseif (in_array($key, self::URL_KEYS, true)) {
                $problems[] = (string) __('sites.runtime.problems.env_url', ['key' => $key]);
            } elseif (in_array($key, self::SHARED_KEYS, true)) {
                $problems[] = (string) __('sites.runtime.problems.env_shared', ['key' => $key]);
            } elseif (! is_string($value) || preg_match('/[\r\n\0]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
                $problems[] = (string) __('sites.runtime.problems.env_value', ['key' => $key]);
            }
        }

        return $problems;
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
