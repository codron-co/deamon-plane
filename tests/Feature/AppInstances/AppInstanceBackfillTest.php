<?php

namespace Tests\Feature\AppInstances;

use App\Enums\AppInstanceKind;
use App\Enums\AppInstanceStatus;
use App\Models\AppInstance;
use App\Models\Site;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AppInstanceBackfillTest extends AppInstanceTestCase
{
    public function test_every_deamon_site_gets_its_own_record_and_keeps_its_row(): void
    {
        $active = $this->site('canli', 'app-1');
        $archived = $this->site('arsiv', 'app-2');
        $archived->delete();
        $draft = $this->site('taslak');
        $mail = Site::factory()->mailOnly()->create();
        $before = $this->rebuild();

        $this->assertSame($before, $this->siteRows());
        foreach ([[$active, 'app-1', AppInstanceStatus::Active], [$archived, 'app-2', AppInstanceStatus::Active], [$draft, null, AppInstanceStatus::Pending]] as [$site, $uuid, $status]) {
            $instance = AppInstance::query()->findOrFail(DB::table('sites')->where('id', $site->id)->value('app_instance_id'));
            $this->assertSame([AppInstanceKind::Dedicated, $uuid, $status, $site->slug, $site->channel], [$instance->kind, $instance->coolify_uuid, $instance->status, $instance->name, $instance->channel]);
        }
        $this->assertNull(DB::table('sites')->where('id', $mail->id)->value('app_instance_id'));
        $this->assertDatabaseCount('app_instances', 3);
    }

    public function test_a_uuid_two_sites_already_share_is_kept_and_reported(): void
    {
        [$one, $two] = $this->sharingSites();
        $this->site('tek', 'app-1');
        Log::spy();
        $before = $this->rebuild();

        $this->assertSame($before, $this->siteRows());
        $rows = AppInstance::query()->where('status', AppInstanceStatus::Conflict)->get();
        $this->assertCount(2, $rows);
        $this->assertSame([[null, self::SHARED_APP], [null, self::SHARED_APP]], $rows->map(fn ($row) => [$row->coolify_uuid, $row->conflict_uuid])->all());
        $this->assertNotSame($one->refresh()->app_instance_id, $two->refresh()->app_instance_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'app_instances.shared_coolify_app'
            && $context['site_slugs'] === ['bir', 'iki']);
    }

    public function test_running_it_again_after_a_half_finished_run_changes_only_what_is_missing(): void
    {
        $done = $this->site('bitti', 'app-1');
        $left = $this->site('kaldi', 'app-2');
        $kept = $done->app_instance_id;
        DB::table('sites')->where('id', $left->id)->update(['app_instance_id' => null]);
        DB::table('app_instances')->where('id', $left->app_instance_id)->delete();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame($kept, $done->refresh()->app_instance_id);
        $this->assertSame('app-2', $left->refresh()->appInstance->coolify_uuid);
        $this->assertDatabaseCount('app_instances', 2);
    }

    public function test_an_instance_with_sites_cannot_be_deleted(): void
    {
        $site = $this->pooledSite();

        $this->expectException(QueryException::class);
        $site->appInstance->delete();
    }

    /**
     * Drops what the migration added and runs it on the sites as they are.
     *
     * @return array<int, mixed> the site rows before it ran
     */
    private function rebuild(): array
    {
        Schema::withoutForeignKeyConstraints(fn () => $this->migration()->down());
        $this->assertFalse(Schema::hasTable('app_instances') || Schema::hasTable('tenant_revisions') || Schema::hasColumn('sites', 'tenant_revision'));
        $before = $this->siteRows();
        $this->migration()->up();

        return $before;
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_28_100000_create_app_instances_table.php');
    }

    /**
     * @return array<int, mixed>
     */
    private function siteRows(): array
    {
        return DB::table('sites')->orderBy('id')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, ['app_instance_id' => 1]))->all();
    }
}
