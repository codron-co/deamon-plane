<?php

namespace Tests\Feature\AppInstances;

use App\Enums\AppInstanceStatus;
use App\Enums\Channel;
use App\Models\AppInstance;
use App\Models\Site;
use App\Services\Coolify\SharedApplicationException;
use App\Services\Sites\SiteAppOwnershipException;
use Closure;
use Illuminate\Support\Facades\DB;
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

    public function test_a_mail_customer_loaded_without_its_kind_gets_no_record(): void
    {
        $mail = Site::factory()->mailOnly()->create(['slug' => 'posta']);

        Site::withMail()->whereKey($mail->id)->first(['id', 'slug'])->forceFill(['slug' => 'posta-iki'])->save();

        $this->assertDatabaseHas('sites', ['id' => $mail->id, 'slug' => 'posta-iki', 'app_instance_id' => null]);
        $this->assertDatabaseCount('app_instances', 0);
    }

    public function test_the_list_shows_records_that_no_longer_match_their_site(): void
    {
        $one = $this->site('bir', 'app-1');
        $this->site('iki', 'app-2');
        $this->artisan('ops:app-instances')->expectsOutputToContain('OK')->assertExitCode(0);

        DB::table('sites')->where('id', $one->id)->update(['coolify_app_uuid' => 'app-9']);

        $this->artisan('ops:app-instances')->expectsOutputToContain('DRIFT bir site=app-9 record=app-1')->assertExitCode(1);
        $this->assertSame('app-1', $one->appInstance->fresh()->coolify_uuid);
    }

    public function test_repair_does_not_depend_on_the_order_of_the_sites(): void
    {
        // Every record holds the uuid the next site has now, in both id orders.
        $sites = [$this->site('bir', 'app-1'), $this->site('iki', 'app-2'), $this->site('uc', 'app-3')];
        foreach ([['app-2', 'app-3', 'app-1'], ['app-3', 'app-1', 'app-2']] as $uuids) {
            DB::table('sites')->update(['coolify_app_uuid' => null]);
            foreach ($sites as $i => $site) {
                DB::table('sites')->where('id', $site->id)->update(['coolify_app_uuid' => $uuids[$i]]);
            }

            $this->artisan('ops:app-instances', ['--repair' => true])->assertExitCode(0);

            $this->assertSame($uuids, array_map(fn (Site $site): ?string => $site->appInstance->fresh()->coolify_uuid, $sites));
        }
    }

    public function test_repair_takes_a_uuid_off_a_record_no_site_uses(): void
    {
        $site = $this->site('bir');
        AppInstance::factory()->create(['name' => 'eski', 'coolify_uuid' => 'app-1']);
        DB::table('sites')->where('id', $site->id)->update(['coolify_app_uuid' => 'app-1']);

        $this->artisan('ops:app-instances')->expectsOutputToContain('DRIFT eski site=- record=app-1')->assertExitCode(1);
        $this->artisan('ops:app-instances', ['--repair' => true])->assertExitCode(0);

        $this->assertSame('app-1', $site->appInstance->fresh()->coolify_uuid);
    }

    public function test_repair_never_takes_an_application_from_a_pool(): void
    {
        $pooled = $this->pooledSite();
        $site = $this->site('bir', 'app-1');
        DB::table('sites')->where('id', $site->id)->update(['coolify_app_uuid' => self::POOL_APP]);
        DB::table('sites')->where('id', $pooled->id)->update(['coolify_app_uuid' => 'app-5']);

        $this->artisan('ops:app-instances', ['--repair' => true])
            ->expectsOutputToContain('DRIFT havuz site=app-5 record=pool:'.self::POOL_APP)
            ->expectsOutputToContain('CONFLICT bir '.self::POOL_APP)
            ->assertExitCode(1);

        $this->assertSame(self::POOL_APP, $pooled->appInstance->fresh()->coolify_uuid);
        $own = $site->appInstance->fresh();
        $this->assertSame([null, self::POOL_APP, AppInstanceStatus::Conflict], [$own->coolify_uuid, $own->conflict_uuid, $own->status]);
    }

    public function test_a_repair_that_fails_leaves_everything_as_it_was(): void
    {
        $one = $this->site('bir', 'app-1');
        $two = $this->site('iki', 'app-2');
        DB::table('sites')->where('id', $one->id)->update(['coolify_app_uuid' => 'app-9']);
        $calls = 0;
        AppInstance::saving(function () use (&$calls): void {
            throw_if(++$calls === 2, new SiteAppOwnershipException('stopped'));
        });

        $this->artisan('ops:app-instances', ['--repair' => true])->expectsOutputToContain('stopped')->assertExitCode(1);

        $this->assertSame(['app-1', 'app-2'], [$one->appInstance->fresh()->coolify_uuid, $two->appInstance->fresh()->coolify_uuid]);
    }

    public function test_a_slug_the_pool_would_refuse_keeps_the_site_out(): void
    {
        $pool = $this->pooledSite()->app_instance_id;
        $long = $this->site(str_repeat('a', 33));
        $this->assertDenied(fn () => $long->forceFill(['app_instance_id' => $pool])->save());
        $this->assertNotSame($pool, $long->fresh()->app_instance_id);

        $fits = $this->site(str_repeat('b', 32));
        $own = $fits->app_instance_id;
        $fits->forceFill(['app_instance_id' => $pool])->save();
        $this->assertDenied(fn () => $fits->forceFill(['slug' => str_repeat('b', 33)])->save());

        // Its own application takes any slug.
        $fits->refresh()->forceFill(['app_instance_id' => $own, 'slug' => str_repeat('b', 40)])->save();
        $this->assertSame(str_repeat('b', 40), $fits->fresh()->slug);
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
