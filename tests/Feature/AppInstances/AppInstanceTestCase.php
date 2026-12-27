<?php

namespace Tests\Feature\AppInstances;

use App\Enums\SiteStatus;
use App\Models\AppInstance;
use App\Models\CoolifyConnection;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class AppInstanceTestCase extends TestCase
{
    use RefreshDatabase;

    protected const POOL_APP = 'pool-app';

    protected const SHARED_APP = 'shared-app';

    protected CoolifyConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->connection = CoolifyConnection::factory()->create();
        config()->set('ops.coolify.rate.min_interval_ms', 0);
    }

    protected function site(string $slug, ?string $uuid = null, array $attributes = []): Site
    {
        return Site::factory()->withSecrets()->create([
            'slug' => $slug,
            'name' => ucfirst($slug),
            'primary_domain' => $slug.'.example.test',
            'status' => SiteStatus::Active,
            'coolify_app_uuid' => $uuid,
            'coolify_connection_id' => $this->connection->id,
            ...$attributes,
        ])->refresh();
    }

    protected function pooledSite(string $slug = 'havuz', array $attributes = []): Site
    {
        $pool = AppInstance::query()->where('coolify_uuid', self::POOL_APP)->first()
            ?? AppInstance::factory()->pool(self::POOL_APP)->create(['name' => 'pool-beta']);
        $site = $this->site($slug, null, $attributes);
        $own = $site->app_instance_id;
        $site->forceFill(['app_instance_id' => $pool->id])->save();
        AppInstance::query()->whereKey($own)->delete();

        return $site->refresh();
    }

    /**
     * Two sites that already share an application: written past the model, as an
     * older Plane could.
     *
     * @return array{0: Site, 1: Site}
     */
    protected function sharingSites(): array
    {
        $sites = [$this->site('bir'), $this->site('iki')];
        foreach ($sites as $site) {
            DB::table('sites')->where('id', $site->id)->update(['coolify_app_uuid' => self::SHARED_APP]);
            DB::table('app_instances')->where('id', $site->app_instance_id)->update(['conflict_uuid' => self::SHARED_APP, 'status' => 'conflict']);
        }

        return [$sites[0]->refresh(), $sites[1]->refresh()];
    }
}
