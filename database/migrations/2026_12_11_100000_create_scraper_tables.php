<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scraping credits: one wallet per site, add-on packs, worker reservations and an
 * append-only ledger. See docs/modules/scraper-credits.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scraper_wallets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->unique()->constrained('sites')->cascadeOnDelete();
            $table->string('package', 16)->default('free');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->unsignedInteger('package_credits_left')->default(0);
            $table->unsignedInteger('free_credits_left')->default(0);
            $table->unsignedInteger('free_places_left')->default(0);
            // CMS push state (POST /internal/control/v1/scraping); never the token itself.
            $table->timestamp('settings_pushed_at')->nullable();
            $table->timestamp('settings_push_failed_at')->nullable();
            $table->string('settings_push_error', 255)->nullable();
            $table->timestamps();

            $table->index('period_end', 'scraper_wallets_period_end_idx');
        });

        Schema::create('scraper_credit_packs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('scraper_wallet_id')->constrained('scraper_wallets')->cascadeOnDelete();
            $table->string('source', 16)->default('purchase');
            $table->unsignedInteger('credits_total');
            $table->unsignedInteger('credits_left');
            $table->timestamp('expires_at');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['scraper_wallet_id', 'expires_at'], 'scraper_packs_wallet_expires_idx');
        });

        Schema::create('scraper_reservations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('scraper_wallet_id')->constrained('scraper_wallets')->cascadeOnDelete();
            $table->string('run_ref', 100);
            $table->unsignedInteger('credits');
            $table->unsignedInteger('places');
            // Where the reserved credits came from: free_credits, free_places, package, packs{id: n}.
            $table->json('allocation');
            // Period the free / package buckets belonged to; after a renewal they are not refunded.
            $table->timestamp('period_start')->nullable();
            $table->string('status', 16)->default('reserved');
            $table->unsignedInteger('used_credits')->nullable();
            $table->unsignedInteger('used_places')->nullable();
            $table->unsignedInteger('refunded')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['scraper_wallet_id', 'run_ref'], 'scraper_reservations_run_idx');
            $table->index(['status', 'created_at'], 'scraper_reservations_status_idx');
        });

        Schema::create('scraper_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('scraper_wallet_id')->constrained('scraper_wallets')->cascadeOnDelete();
            $table->string('type', 16);
            // Signed: + adds to the balance, - takes from it.
            $table->integer('credits')->default(0);
            $table->integer('places')->default(0);
            $table->string('run_ref', 100)->nullable();
            $table->string('reservation_id', 26)->nullable();
            $table->json('meta')->nullable();
            // worker | system | user:<id>
            $table->string('actor', 32);
            $table->timestamp('created_at')->nullable();

            $table->index(['scraper_wallet_id', 'id'], 'scraper_ledger_wallet_idx');
            $table->index('reservation_id', 'scraper_ledger_reservation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scraper_ledger_entries');
        Schema::dropIfExists('scraper_reservations');
        Schema::dropIfExists('scraper_credit_packs');
        Schema::dropIfExists('scraper_wallets');
    }
};
