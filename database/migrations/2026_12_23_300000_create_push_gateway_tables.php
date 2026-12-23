<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mobile app record of a site and the central push gateway (docs/modules/push-gateway.md). */
return new class extends Migration
{
    public function up(): void
    {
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

        Schema::create('site_mobile_apps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->unique()->constrained('sites')->cascadeOnDelete();
            $table->string('ios_bundle_id', 155)->nullable()->index();
            $table->string('apple_team_id', 10)->nullable();
            $table->string('android_package', 155)->nullable()->index();
            $table->json('android_sha256')->nullable();
            $table->json('supported_tabs')->nullable();
            $table->boolean('push_enabled')->default(false);
            $table->foreignUlid('apns_production_credential_id')->nullable()->constrained('push_credentials', indexName: 'site_mobile_apps_apns_production_fk')->restrictOnDelete();
            $table->foreignUlid('apns_sandbox_credential_id')->nullable()->constrained('push_credentials', indexName: 'site_mobile_apps_apns_sandbox_fk')->restrictOnDelete();
            $table->foreignUlid('fcm_credential_id')->nullable()->constrained('push_credentials', indexName: 'site_mobile_apps_fcm_fk')->restrictOnDelete();
            // What the CMS accepted last (hash of the pushed body).
            $table->string('configured_hash', 64)->nullable();
            $table->timestamp('configured_at')->nullable();
            $table->timestamp('configure_failed_at')->nullable();
            $table->string('configure_error', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('push_gateway_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('paused_at')->nullable();
            $table->timestamps();
        });

        // One row per send call. Holds neither device tokens nor the text of the notification.
        Schema::create('push_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('body_hash', 64);
            $table->unsignedSmallInteger('device_count');
            $table->json('results')->nullable();
            $table->timestamp('running_until')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['site_id', 'request_id']);
        });

        Schema::create('push_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->date('day')->index();
            $table->string('platform', 8);
            $table->string('status', 16);
            $table->string('reason', 48)->default('');
            $table->unsignedInteger('total')->default(0);
            $table->unique(['site_id', 'day', 'platform', 'status', 'reason'], 'push_daily_counts_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_daily_counts');
        Schema::dropIfExists('push_requests');
        Schema::dropIfExists('push_gateway_settings');
        Schema::dropIfExists('site_mobile_apps');
        Schema::dropIfExists('push_credentials');
    }
};
