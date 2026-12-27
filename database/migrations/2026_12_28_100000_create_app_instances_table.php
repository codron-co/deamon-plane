<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Who a Coolify application belongs to: one site (`dedicated`) or a shared pool.
 *
 * Only adds. Every existing Deamon site gets its own dedicated row; `sites` keeps
 * `coolify_app_uuid`. Every step checks what is already there, so a run that stopped
 * half-way (MySQL commits DDL at once) can simply run again.
 *
 * Sites that already share a uuid are not touched: each gets a row with status
 * `conflict` and the uuid in `conflict_uuid`, a warning goes to the log, and
 * `php artisan ops:app-instances` lists them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_instances')) {
            Schema::create('app_instances', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('kind', 16)->index();
                $table->string('name');
                $table->string('channel')->nullable();
                // Unique: the database refuses a second owner of one application.
                $table->string('coolify_uuid')->nullable()->unique();
                $table->string('conflict_uuid')->nullable()->index();
                $table->string('status', 16)->default('pending')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('sites', 'app_instance_id')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->foreignUlid('app_instance_id')->nullable()->constrained('app_instances')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('tenant_revisions')) {
            // Last record number per pool slug. Not on `sites`: a pool refuses a slug that
            // comes back with a lower number, so it outlives the site row and a slug change.
            Schema::create('tenant_revisions', function (Blueprint $table): void {
                $table->string('slug', 32)->primary();
                $table->unsignedBigInteger('revision')->default(0);
                $table->timestamps();
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_revisions');

        if (Schema::hasColumn('sites', 'app_instance_id')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('app_instance_id');
            });
        }

        Schema::dropIfExists('app_instances');
    }

    private function backfill(): void
    {
        // Mail-only customers have no application. Archived sites do: theirs keeps running until purge.
        $sites = DB::table('sites')->where('kind', '!=', 'mail')->orderBy('id')
            ->get(['id', 'slug', 'channel', 'coolify_app_uuid', 'app_instance_id']);

        $key = static fn (mixed $uuid): string => strtolower(trim((string) $uuid));
        $holders = [];
        foreach ($sites as $site) {
            if ($key($site->coolify_app_uuid) !== '') {
                $holders[$key($site->coolify_app_uuid)][] = $site;
            }
        }

        foreach ($sites as $site) {
            if ($site->app_instance_id !== null) {
                continue;
            }

            $uuid = trim((string) $site->coolify_app_uuid);
            $shared = $uuid !== '' && (count($holders[$key($uuid)]) > 1
                || DB::table('app_instances')->where('coolify_uuid', $uuid)->exists());

            DB::transaction(function () use ($site, $uuid, $shared): void {
                $id = strtolower((string) Str::ulid());

                DB::table('app_instances')->insert([
                    'id' => $id,
                    'kind' => 'dedicated',
                    'name' => $site->slug,
                    'channel' => $site->channel,
                    'coolify_uuid' => $uuid === '' || $shared ? null : $uuid,
                    'conflict_uuid' => $shared ? $uuid : null,
                    'status' => match (true) {
                        $uuid === '' => 'pending',
                        $shared => 'conflict',
                        default => 'active',
                    },
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('sites')->where('id', $site->id)->update(['app_instance_id' => $id]);
            });
        }

        foreach ($holders as $uuid => $sharing) {
            if (count($sharing) > 1) {
                Log::warning('app_instances.shared_coolify_app', [
                    'coolify_app_uuid' => $uuid,
                    'site_slugs' => array_column($sharing, 'slug'),
                ]);
            }
        }
    }
};
