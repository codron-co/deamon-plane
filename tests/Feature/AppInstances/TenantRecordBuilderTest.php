<?php

namespace Tests\Feature\AppInstances;

use App\Enums\AppInstanceKind;
use App\Enums\SiteStatus;
use App\Enums\TenantState;
use App\Models\AppInstance;
use App\Models\DatabaseServer;
use App\Models\RedisServer;
use App\Models\Site;
use App\Services\Sites\Runtime\DedicatedRuntime;
use App\Services\Sites\Runtime\PoolRuntime;
use App\Services\Sites\Runtime\SiteRuntime;
use App\Services\Sites\Runtime\SiteRuntimeException;
use App\Services\Sites\Runtime\SiteRuntimes;
use App\Services\Sites\Runtime\TenantRecord;
use App\Services\Sites\Runtime\TenantRecordBuilder;
use App\Services\Sites\Runtime\TenantRecordException;
use App\Services\Sites\SiteLifecycleException;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

class TenantRecordBuilderTest extends AppInstanceTestCase
{
    private const DB_PASSWORD = 'db-pass-never-show';

    private const REDIS_PASSWORD = 'redis-pass-never-show';

    public function test_the_record_has_the_shape_of_contract_v1(): void
    {
        $site = $this->tenant('beyaz');

        $record = json_decode(app(TenantRecordBuilder::class)->preview($site)->toJson(), true);

        $this->assertSame(['version', 'slug', 'revision', 'state', 'hosts', 'limits', 'env'], array_keys($record));
        $this->assertSame([1, 'beyaz', 1, 'active'], [$record['version'], $record['slug'], $record['revision'], $record['state']]);
        $this->assertSame('beyaz.example.test', $record['hosts'][0]);
        $this->assertSame(['web_children' => 4, 'ops_children' => 2, 'memory_mb' => 256], $record['limits']);
        $this->assertEquals([
            'APP_URL' => 'https://beyaz.example.test',
            'DEAMON_SITE_HOST' => 'beyaz.example.test',
            'APP_KEY' => $site->app_key_encrypted,
            'CONTROL_PLANE_AGENT_SECRET' => $site->agent_secret_encrypted,
            'DB_HOST' => 'deamon-db-mysql', 'DB_PORT' => '3306', 'DB_DATABASE' => 'site_beyaz', 'DB_USERNAME' => 'site_beyaz', 'DB_PASSWORD' => self::DB_PASSWORD,
            'REDIS_HOST' => 'deamon-redis', 'REDIS_PORT' => '6379', 'REDIS_USERNAME' => 'site_beyaz', 'REDIS_PASSWORD' => self::REDIS_PASSWORD,
            'REDIS_DB' => (string) $site->redis_db, 'REDIS_CACHE_DB' => (string) ($site->redis_db + 1), 'REDIS_PREFIX' => 'site_beyaz:',
        ], $record['env']);
    }

    public function test_only_an_issued_record_uses_up_a_revision(): void
    {
        $site = $this->tenant('beyaz');
        $builder = app(TenantRecordBuilder::class);

        $this->assertSame([1, 1, 1, 2, 3], [
            $builder->preview($site)->revision, $builder->preview($site)->revision,
            $builder->issue($site)->revision, $builder->issue($site)->revision, $builder->preview($site)->revision,
        ]);

        $site->forceFill(['slug' => 'Gecersiz_Slug'])->save();
        $this->assertProblem('slug', fn () => $builder->issue($site));
        $this->assertSame(['beyaz' => 2], DB::table('tenant_revisions')->pluck('revision', 'slug')->all());
    }

    public function test_the_counter_belongs_to_the_slug_and_outlives_the_site(): void
    {
        $builder = app(TenantRecordBuilder::class);
        $first = $this->tenant('beyaz');
        $builder->issue($first);
        $builder->issue($first);

        $first->forceFill(['slug' => 'kara'])->save();
        $this->assertSame(1, $builder->issue($first)->revision);
        $this->assertSame(3, $builder->issueRemoval('beyaz')->revision);

        $first->forceDelete();
        $this->assertSame(2, $builder->issueRemoval('kara')->revision);

        $again = $this->tenant('kara');
        $this->assertSame(3, $builder->preview($again)->revision);
        $this->assertSame([3, 4], [$builder->issue($again)->revision, $builder->issue($again)->revision]);
    }

    public function test_a_removed_tenant_is_a_tombstone_without_settings(): void
    {
        $builder = app(TenantRecordBuilder::class);
        // Nothing but the slug is needed: a broken site can be removed too.
        $site = $this->site('beyaz', null, ['app_key_encrypted' => null]);

        $this->assertSame('{"version":1,"slug":"beyaz","revision":1,"state":"removed"}', $builder->previewRemoval($site)->toJson());
        $this->assertSame('{"version":1,"slug":"beyaz","revision":1,"state":"removed"}', $builder->issueRemoval('beyaz')->toJson());
        $this->assertSame(['version', 'slug', 'revision', 'state'], array_keys($builder->previewRemoval($site)->summary()));
        $this->assertProblem('slug', fn () => $builder->issueRemoval('Gecersiz_Slug'));

        // A full record never says "removed".
        $this->expectException(LogicException::class);
        $builder->preview($this->tenant('kara'), TenantState::Removed);
    }

    public function test_deleting_a_pooled_site_asks_for_its_removal(): void
    {
        $site = $this->pooledSite('beyaz', ['app_key_encrypted' => null]);

        // Any other record would fail on the missing key; a removal needs none.
        try {
            app(SiteRuntimes::class)->for($site)->delete($site);
            $this->fail('Looked like a success.');
        } catch (SiteRuntimeException $exception) {
            $this->assertNotInstanceOf(TenantRecordException::class, $exception);
        }
    }

    public function test_limits_outside_the_contract_are_refused(): void
    {
        $site = $this->tenant('beyaz');
        $builder = app(TenantRecordBuilder::class);

        foreach (['web_children' => [1, 16], 'ops_children' => [1, 8], 'memory_mb' => [64, 1024]] as $limit => [$min, $max]) {
            $default = config('ops.pool.limits.'.$limit);
            foreach ([$min, $max] as $edge) {
                config()->set('ops.pool.limits.'.$limit, $edge);
                $this->assertSame($edge, $builder->preview($site)->limits[$limit]);
            }
            foreach ([$min - 1, $max + 1] as $outside) {
                config()->set('ops.pool.limits.'.$limit, $outside);
                $this->assertStringContainsString($limit, $this->assertProblem('limits', fn () => $builder->preview($site))->getMessage());
            }
            config()->set('ops.pool.limits.'.$limit, $default);
        }
    }

    public function test_every_required_key_is_checked(): void
    {
        $required = (new ReflectionClassConstant(TenantRecordBuilder::class, 'REQUIRED'))->getValue();

        $this->assertEqualsCanonicalizing(['APP_URL', 'APP_KEY', 'CONTROL_PLANE_AGENT_SECRET', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
            'REDIS_HOST', 'REDIS_USERNAME', 'REDIS_PASSWORD', 'REDIS_PREFIX'], $required);
    }

    /**
     * @return array<string, array{0: SiteStatus, 1: string}>
     */
    public static function states(): array
    {
        return [
            'active' => [SiteStatus::Active, 'active'],
            'a failed deploy keeps serving' => [SiteStatus::Error, 'active'],
            'draft' => [SiteStatus::Draft, 'maintenance'],
            'stopped' => [SiteStatus::Stopped, 'suspended'],
            'retired' => [SiteStatus::Archived, 'suspended'],
        ];
    }

    #[DataProvider('states')]
    public function test_the_state_follows_the_site_status(SiteStatus $status, string $state): void
    {
        $site = $this->tenant('beyaz', ['status' => $status]);

        $this->assertSame($state, app(TenantRecordBuilder::class)->preview($site)->state->value);
        $this->assertSame('readonly', app(TenantRecordBuilder::class)->preview($site, TenantState::ReadOnly)->state->value);
    }

    public function test_a_slug_the_pool_would_refuse_is_refused_here(): void
    {
        foreach (['-basta', 'sonda-', 'Buyuk', 'alt_cizgi', str_repeat('a', 33)] as $i => $slug) {
            $site = $this->tenant('s'.$i);
            $site->forceFill(['slug' => $slug])->save();
            $this->assertProblem('slug', fn () => app(TenantRecordBuilder::class)->preview($site));
        }
        $this->assertSame(32, strlen(app(TenantRecordBuilder::class)->preview($this->tenant(str_repeat('b', 32)))->slug));
    }

    public function test_a_host_of_another_site_is_refused_even_when_that_site_is_archived(): void
    {
        $site = $this->tenant('beyaz');
        $other = $this->site('kara');
        $other->forceFill(['temporary_domain' => 'beyaz.example.test'])->save();
        $other->delete();

        $this->assertProblem('host_taken', fn () => app(TenantRecordBuilder::class)->preview($site));

        $other->forceFill(['temporary_domain' => null])->save();
        $this->assertContains('beyaz.example.test', app(TenantRecordBuilder::class)->preview($site)->hosts);
    }

    public function test_a_wildcard_or_broken_host_is_refused(): void
    {
        foreach (['*.example.test', 'bos luk.test', 'tek'] as $i => $host) {
            $this->assertProblem('host', fn () => app(TenantRecordBuilder::class)->preview($this->tenant('h'.$i, ['primary_domain' => $host])));
        }
    }

    public function test_settings_obey_the_env_rules_and_never_show_a_value(): void
    {
        $site = $this->tenant('beyaz');
        $builder = app(TenantRecordBuilder::class);
        $this->assertContains('MAIL_FROM_NAME', $builder->preview($site, settings: ['MAIL_FROM_NAME' => 'Beyaz'])->envKeys());

        $bad = [
            ...array_fill_keys(['DEAMON_CHANNEL', 'CONTROL_PLANE_HOST_ALLOWLIST', 'DB_CONNECTION', 'REDIS_CLIENT', 'QUEUE_CONNECTION', 'QUEUE_FAILED_DRIVER',
                'CACHE_STORE', 'SESSION_DRIVER', 'BROADCAST_CONNECTION', 'FILESYSTEM_DISK', 'MAIL_MAILER', 'LOG_CHANNEL'], ['env_shared', 'gizli-deger']),
            ...array_fill_keys(['DEAMON_TENANTS_ROOT', 'DEAMON_POOL_SCHEDULER', 'DEAMON_ENV_ENCODED', 'DEAMON_THEMES_PATH', 'APP_RUNNING_IN_CONSOLE',
                'BOT_SHIELD_PASS_KEY', 'BOT_SHIELD_NGINX_BINARY', 'HOME', 'USER', 'TMPDIR', 'DEAMON_TENANCY', 'DEAMON_TENANT', 'LARAVEL_STORAGE_PATH', 'APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_SERVICES_CACHE',
                'APP_PACKAGES_CACHE', 'APP_EVENTS_CACHE', 'VIEW_COMPILED_PATH', 'PATH', 'LD_PRELOAD', 'PHP_INI_SCAN_DIR'], ['env_pool', 'gizli-deger']),
            'APP_KEY' => ['env_owned', 'gizli-deger'],
            'DB_URL' => ['env_url', 'mysql://x:gizli-deger@baska/y'],
            'REDIS_URL' => ['env_url', 'redis://x:gizli-deger@baska'],
            'kucuk' => ['env_key', 'gizli-deger'],
            'SATIR' => ['env_value', "gizli-deger\nPATH=/x"],
            'DONUS' => ['env_value', "gizli-deger\r"],
            'BOS_BAYT' => ['env_value', "gizli-deger\0"],
            'BOZUK' => ['env_value', "gizli-deger\xff"],
        ];
        foreach ($bad as $key => [$problem, $value]) {
            $exception = $this->assertProblem($problem, fn () => $builder->preview($site, settings: [$key => $value]));
            $this->assertStringNotContainsString('gizli-deger', (string) $exception);
        }
    }

    public function test_a_line_break_in_a_stored_secret_is_refused_without_showing_it(): void
    {
        $site = $this->tenant('beyaz', ['db_password_encrypted' => "gizli\nPATH=/x"]);

        $this->assertStringNotContainsString('gizli', (string) $this->assertProblem('env_value', fn () => app(TenantRecordBuilder::class)->preview($site)));
    }

    public function test_a_site_without_secrets_or_on_its_own_database_has_no_record(): void
    {
        $this->assertProblem('env_missing', fn () => app(TenantRecordBuilder::class)->preview($this->tenant('a', ['app_key_encrypted' => null])));
        $this->assertProblem('local_database', fn () => app(TenantRecordBuilder::class)->preview($this->site('b')));
        $this->assertProblem('local_redis', fn () => app(TenantRecordBuilder::class)->preview($this->site('c')));
    }

    /**
     * @return array<string, array{0: Closure(TenantRecord): string}>
     */
    public static function dumps(): array
    {
        return [
            'print_r' => [fn (TenantRecord $r): string => print_r($r, true)],
            'var_dump' => [function (TenantRecord $r): string {
                ob_start();
                var_dump($r);

                return (string) ob_get_clean();
            }],
            'var_export' => [fn (TenantRecord $r): string => var_export($r, true)],
            'dump and dd' => [fn (TenantRecord $r): string => (string) (new CliDumper)->dump((new VarCloner)->cloneVar($r), true)],
            'dump inside an array' => [fn (TenantRecord $r): string => (string) (new CliDumper)->dump((new VarCloner)->cloneVar(['x' => [$r]]), true)],
            'json_encode' => [fn (TenantRecord $r): string => json_encode($r).json_encode($r->summary())],
            'array cast' => [fn (TenantRecord $r): string => print_r((array) $r, true)],
            'log context' => [fn (TenantRecord $r): string => (new LineFormatter)->format(new LogRecord(new DateTimeImmutable, 'x', Level::Info, 'x', ['record' => $r]))],
        ];
    }

    #[DataProvider('dumps')]
    public function test_a_dump_shows_no_secret(Closure $dump): void
    {
        $site = $this->tenant('beyaz');
        $record = app(TenantRecordBuilder::class)->issue($site);
        $this->assertStringContainsString(self::DB_PASSWORD, $record->toJson());

        $seen = $dump($record);

        $this->assertStringContainsString('beyaz', $seen);
        foreach ([self::DB_PASSWORD, self::REDIS_PASSWORD, (string) $site->app_key_encrypted, (string) $site->agent_secret_encrypted] as $secret) {
            $this->assertStringNotContainsString($secret, $seen);
        }
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_a_record_is_neither_serialized_nor_copied(): void
    {
        $record = app(TenantRecordBuilder::class)->issue($this->tenant('beyaz'));

        foreach ([fn () => serialize($record), fn () => serialize(['job' => $record]), fn () => clone $record] as $copy) {
            try {
                $copy();
                $copied = true;
            } catch (LogicException) {
                $copied = false;
            }
            $this->assertFalse($copied);
        }
    }

    /**
     * @return array<string, array{0: Closure(SiteRuntime, Site): mixed}>
     */
    public static function operations(): array
    {
        return [
            'provision' => [fn (SiteRuntime $r, Site $s) => $r->provision($s)],
            'bind domains' => [fn (SiteRuntime $r, Site $s) => $r->bindDomains($s)],
            'write settings' => [fn (SiteRuntime $r, Site $s) => $r->writeSettings($s, ['MAIL_FROM_NAME' => 'x'])],
            'suspend' => [fn (SiteRuntime $r, Site $s) => $r->suspend($s)],
            'resume' => [fn (SiteRuntime $r, Site $s) => $r->resume($s)],
            'delete' => [fn (SiteRuntime $r, Site $s) => $r->delete($s)],
            'move' => [fn (SiteRuntime $r, Site $s) => $r->move($s, AppInstance::factory()->pool('p2')->create())],
        ];
    }

    #[DataProvider('operations')]
    public function test_a_pool_operation_says_it_does_not_exist_yet_and_changes_nothing(Closure $operation): void
    {
        Http::fake();
        Log::spy();
        $site = $this->tenant('beyaz', pooled: true);
        $runtime = app(SiteRuntimes::class)->for($site);
        $this->assertInstanceOf(PoolRuntime::class, $runtime);
        $before = $site->fresh()->getAttributes();

        try {
            $operation($runtime, $site);
            $this->fail('Looked like a success.');
        } catch (SiteRuntimeException $exception) {
            $this->assertStringContainsString(explode('”', __('sites.runtime.not_yet', ['site' => 'beyaz', 'operation' => 'x']))[1], $exception->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame($before, $site->fresh()->getAttributes());
    }

    public function test_a_dedicated_site_uses_the_existing_services(): void
    {
        Http::fake(['*' => Http::response(['message' => 'ok'])]);
        $site = $this->site('tek', 'app-1');
        $runtime = app(SiteRuntimes::class)->for($site);
        $this->assertInstanceOf(DedicatedRuntime::class, $runtime);
        $this->assertSame(AppInstanceKind::Dedicated, $runtime->kind());

        $runtime->suspend($site);
        $this->assertSame(SiteStatus::Stopped, $site->fresh()->status);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/applications/app-1/stop'));

        $runtime->resume($site->refresh());
        Http::assertSent(fn ($request): bool => str_ends_with(strtok($request->url(), '?'), '/applications/app-1/start'));

        $runtime->writeSettings($site->refresh(), ['MAIL_FROM_NAME' => 'Tek']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/applications/app-1/envs') && $request->method() !== 'GET');

        try {
            $runtime->suspend($this->site('taslak', null, ['status' => SiteStatus::Draft]));
            $this->fail('The service rules were skipped.');
        } catch (SiteLifecycleException) {
        }

        $site->refresh()->delete();
        $runtime->delete($site);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/applications/app-1'));
        $this->assertNull(Site::withTrashed()->find($site->id));

        $this->expectException(SiteRuntimeException::class);
        $runtime->move($this->site('iki', 'app-2'), AppInstance::factory()->pool('p')->create());
    }

    private function tenant(string $slug, array $attributes = [], bool $pooled = false): Site
    {
        $database = DatabaseServer::query()->first() ?? DatabaseServer::factory()->create();
        $redis = RedisServer::query()->first() ?? RedisServer::factory()->create();
        $attributes += [
            'database_server_id' => $database->id,
            'db_database' => 'site_'.$slug,
            'db_username' => substr('site_'.$slug, 0, 32),
            'db_password_encrypted' => self::DB_PASSWORD,
            'redis_server_id' => $redis->id,
            'redis_db' => 2 + 2 * Site::query()->count(),
            'redis_username' => 'site_'.$slug,
            'redis_password_encrypted' => self::REDIS_PASSWORD,
            'redis_shared' => true,
        ];

        return $pooled ? $this->pooledSite($slug, $attributes) : $this->site($slug, null, $attributes);
    }

    private function assertProblem(string $problem, Closure $call): TenantRecordException
    {
        try {
            $call();
        } catch (TenantRecordException $exception) {
            foreach (preg_split('/:[a-z]+/', __('sites.runtime.problems.'.$problem)) as $part) {
                $this->assertStringContainsString($part, $exception->getMessage());
            }

            return $exception;
        }
        $this->fail('A record was built.');
    }
}
