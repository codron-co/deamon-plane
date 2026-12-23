<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile app record of a site and the central push gateway (docs/modules/push-gateway.md).
 *
 * MySQL has no transaction around these statements and makes every index and foreign key after its
 * table: each step looks first, so a migration that stopped halfway can simply run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('push_credentials')) {
            Schema::create('push_credentials', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->string('kind', 8);
                $table->string('label', 80);
                // APNs only: production, sandbox or all.
                $table->string('environment', 16)->nullable();
                // Last four characters of the key id; the only part of the key that is ever shown.
                $table->string('last4', 4);
                // Encrypted by the model's cast; ids and private key together.
                $table->text('secret');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('site_mobile_apps')) {
            Schema::create('site_mobile_apps', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('site_id');
                $table->string('ios_bundle_id', 155)->nullable();
                $table->string('apple_team_id', 10)->nullable();
                $table->string('android_package', 155)->nullable();
                $table->json('android_sha256')->nullable();
                $table->json('supported_tabs')->nullable();
                $table->boolean('push_enabled')->default(false);
                $table->foreignUlid('apns_production_credential_id')->nullable();
                $table->foreignUlid('apns_sandbox_credential_id')->nullable();
                $table->foreignUlid('fcm_credential_id')->nullable();
                // What the CMS accepted last (hash of the pushed body).
                $table->string('configured_hash', 64)->nullable();
                $table->timestamp('configured_at')->nullable();
                $table->timestamp('configure_failed_at')->nullable();
                $table->string('configure_error', 64)->nullable();
                $table->timestamps();
            });
        }
        $this->index('site_mobile_apps', ['site_id'], 'site_mobile_apps_site_id_unique', unique: true);
        $this->index('site_mobile_apps', ['ios_bundle_id'], 'site_mobile_apps_ios_bundle_id_index');
        $this->index('site_mobile_apps', ['android_package'], 'site_mobile_apps_android_package_index');
        $this->foreign('site_mobile_apps', 'site_id', 'sites', 'site_mobile_apps_site_id_foreign', 'cascade');
        $this->foreign('site_mobile_apps', 'apns_production_credential_id', 'push_credentials', 'site_mobile_apps_apns_production_fk', 'restrict');
        $this->foreign('site_mobile_apps', 'apns_sandbox_credential_id', 'push_credentials', 'site_mobile_apps_apns_sandbox_fk', 'restrict');
        $this->foreign('site_mobile_apps', 'fcm_credential_id', 'push_credentials', 'site_mobile_apps_fcm_fk', 'restrict');

        if (! Schema::hasTable('push_gateway_settings')) {
            Schema::create('push_gateway_settings', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->timestamp('paused_at')->nullable();
                $table->timestamps();
            });
        }

        // One row per send call. Holds neither device tokens nor the text of the notification.
        if (! Schema::hasTable('push_requests')) {
            Schema::create('push_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignUlid('site_id');
                $table->uuid('request_id');
                $table->string('body_hash', 64);
                $table->unsignedSmallInteger('device_count');
                $table->json('results')->nullable();
                $table->timestamp('running_until')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        $this->index('push_requests', ['site_id', 'request_id'], 'push_requests_site_id_request_id_unique', unique: true);
        $this->index('push_requests', ['expires_at'], 'push_requests_expires_at_index');
        $this->foreign('push_requests', 'site_id', 'sites', 'push_requests_site_id_foreign', 'cascade');

        if (! Schema::hasTable('push_daily_counts')) {
            Schema::create('push_daily_counts', function (Blueprint $table) {
                $table->id();
                $table->foreignUlid('site_id');
                $table->date('day');
                $table->string('platform', 8);
                $table->string('status', 16);
                $table->string('reason', 48)->default('');
                $table->unsignedInteger('total')->default(0);
            });
        }
        $this->index('push_daily_counts', ['site_id', 'day', 'platform', 'status', 'reason'], 'push_daily_counts_unique', unique: true);
        $this->index('push_daily_counts', ['day'], 'push_daily_counts_day_index');
        $this->foreign('push_daily_counts', 'site_id', 'sites', 'push_daily_counts_site_id_foreign', 'cascade');
    }

    public function down(): void
    {
        Schema::dropIfExists('push_daily_counts');
        Schema::dropIfExists('push_requests');
        Schema::dropIfExists('push_gateway_settings');
        Schema::dropIfExists('site_mobile_apps');
        Schema::dropIfExists('push_credentials');
    }

    /** @param  list<string>  $columns */
    private function index(string $table, array $columns, string $name, bool $unique = false): void
    {
        if (! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $unique ? $blueprint->unique($columns, $name) : $blueprint->index($columns, $name));
        }
    }

    private function foreign(string $table, string $column, string $on, string $name, string $onDelete): void
    {
        // SQLite keeps no names of foreign keys, so the column decides.
        if (! collect(Schema::getForeignKeys($table))->contains(fn (array $key): bool => $key['columns'] === [$column])) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreign($column, $name)->references('id')->on($on)->onDelete($onDelete));
        }
    }
};
