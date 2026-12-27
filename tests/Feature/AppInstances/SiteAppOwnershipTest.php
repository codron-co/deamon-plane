<?php

namespace Tests\Feature\AppInstances;

use App\Enums\AppInstanceStatus;
use App\Enums\Channel;
use App\Models\AppInstance;
use App\Models\Site;
use App\Services\Coolify\SharedApplicationException;
use App\Services\Sites\SiteAppOwnershipException;
use Closure;
use Illuminate\Support\Facades\Http;

class SiteAppOwnershipTest extends AppInstanceTestCase
{
    public function test_a_site_carries_its_own_record_through_its_life(): void
    {
        $site = $this->site('yeni');
        $id = $site->app_instance_id;
        $this->assertSame(AppInstanceStatus::Pending, $site->appInstance->status);

        $site->forceFill(['coolify_app_uuid' => 'app-1', 'channel' => Channel::Beta])->save();
        $this->assertTrue($site->wasChanged('coolify_app_uuid'));
        $this->assertFalse($site->wasChanged('app_instance_id'));
        $instance = $site->fresh()->appInstance;
        $this->assertSame([$id, 'app-1', Channel::Beta, AppInstanceStatus::Active], [$instance->id, $instance->coolify_uuid, $instance->channel, $instance->status]);

        $site->delete();
        $this->assertDatabaseHas('app_instances', ['id' => $id, 'coolify_uuid' => 'app-1']);
        $site->forceDelete();
        $this->assertDatabaseMissing('app_instances', ['id' => $id]);
    }

    public function test_one_application_cannot_be_written_to_two_sites(): void
    {
        $owner = $this->site('sahibi', 'app-1');
        $other = $this->site('baskasi', 'app-2');

        $this->assertDenied(fn () => $other->forceFill(['coolify_app_uuid' => 'app-1'])->save());
        $this->assertDenied(fn () => $other->fresh()->forceFill(['coolify_app_uuid' => 'app-1'])->saveQuietly());
        $this->assertDenied(fn () => $this->site('ucuncu', 'app-1'));
        $this->assertDenied(fn () => $other->fresh()->forceFill(['app_instance_id' => $owner->app_instance_id])->save());
        $owner->delete();
        $this->assertDenied(fn () => $other->fresh()->forceFill(['coolify_app_uuid' => 'app-1'])->save());

        $this->assertSame('app-2', $other->fresh()->coolify_app_uuid);
        $this->assertDatabaseMissing('sites', ['slug' => 'ucuncu']);
        $this->assertDatabaseCount('app_instances', 2);
    }

    public function test_a_pool_application_cannot_be_given_to_a_site_nor_a_pooled_site_get_its_own(): void
    {
        $pooled = $this->pooledSite();
        $site = $this->site('tek', 'app-1');

        $this->assertDenied(fn () => $site->forceFill(['coolify_app_uuid' => self::POOL_APP])->save());
        $this->assertDenied(fn () => $pooled->forceFill(['coolify_app_uuid' => 'app-9'])->save());
        $this->assertDenied(fn () => $site->fresh()->forceFill(['app_instance_id' => $pooled->app_instance_id])->save());
    }

    public function test_the_instance_cannot_be_mass_assigned(): void
    {
        $site = $this->site('tek', 'app-1');
        $pool = AppInstance::factory()->pool('p')->create();

        $site->fill(['app_instance_id' => $pool->id]);

        $this->assertFalse($site->isDirty('app_instance_id'));
    }

    public function test_sites_that_already_share_can_be_saved_and_are_healed_when_one_leaves(): void
    {
        [$one, $two] = $this->sharingSites();

        $one->forceFill(['notes' => 'x', 'channel' => Channel::Beta])->save();
        $this->assertSame(AppInstanceStatus::Conflict, $one->fresh()->appInstance->status);

        $two->forceFill(['coolify_app_uuid' => null])->save();
        $left = $one->fresh()->appInstance;
        $this->assertSame([self::SHARED_APP, null, AppInstanceStatus::Active], [$left->coolify_uuid, $left->conflict_uuid, $left->status]);
        $this->assertSame(AppInstanceStatus::Pending, $two->fresh()->appInstance->status);
    }

    public function test_a_model_loaded_without_the_columns_does_not_lose_its_application(): void
    {
        $site = $this->site('tek', 'app-1');

        Site::query()->whereKey($site->id)->first(['id', 'slug', 'kind', 'status'])->forceFill(['slug' => 'yeni-ad'])->save();

        $this->assertDatabaseHas('app_instances', ['id' => $site->app_instance_id, 'name' => 'yeni-ad', 'coolify_uuid' => 'app-1', 'status' => 'active']);
        $this->assertDatabaseCount('app_instances', 1);
    }

    public function test_a_pooled_site_cannot_be_erased_from_plane(): void
    {
        $site = $this->pooledSite();
        try {
            $site->forceDelete();
            $this->fail('Deleted.');
        } catch (SharedApplicationException) {
            $this->assertNotNull($site->fresh());
        }
    }

    public function test_the_commands_answer_for_host_scripts_and_clear_an_overlap(): void
    {
        Http::fake();
        $this->site('tek', 'app-1');
        $this->pooledSite();
        [, $two] = $this->sharingSites();

        $this->artisan('ops:app-guard', ['site' => 'tek'])->expectsOutput('APP_GUARD=ok')->assertExitCode(0);
        $this->artisan('ops:app-guard', ['site' => 'app-1'])->assertExitCode(0);
        foreach (['havuz', self::POOL_APP, 'bir', self::SHARED_APP, 'yok', ''] as $refused) {
            $this->artisan('ops:app-guard', ['site' => $refused])->assertExitCode(1);
        }

        $this->artisan('ops:app-instances')->expectsOutputToContain('SHARED '.self::SHARED_APP.' bir, iki')->assertExitCode(1);
        $this->artisan('ops:app-instances', ['--release' => 'tek'])->assertExitCode(1);
        $this->artisan('ops:app-instances', ['--release' => 'iki'])->expectsOutputToContain('RELEASED iki')->assertExitCode(0);
        $this->artisan('ops:app-instances', ['--repair' => true])->assertExitCode(0);
        $this->assertNull($two->fresh()->coolify_app_uuid);
        $this->artisan('ops:app-guard', ['site' => 'bir'])->assertExitCode(0);
        Http::assertNothingSent();
    }

    private function assertDenied(Closure $call): void
    {
        try {
            $call();
        } catch (SiteAppOwnershipException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Allowed.');
    }
}
