<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automation market: flows that customer sites publish for each other.
 * See docs/modules/automation-market.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per site that published, or that an operator marked; its row lock serialises the site's limits.
        Schema::create('automation_market_sites', function (Blueprint $table) {
            $table->foreignUlid('site_id')->primary()->constrained('sites')->cascadeOnDelete();
            $table->boolean('is_official')->default(false);
            $table->timestamp('publish_blocked_at')->nullable();
            $table->string('publish_block_reason', 300)->nullable();
            $table->string('configured_hash', 64)->nullable();
            $table->timestamp('configured_at')->nullable();
            $table->timestamp('configure_failed_at')->nullable();
            $table->string('configure_error', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('automation_market_listings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // null = the publishing site was deleted; a verified listing stays.
            $table->foreignUlid('site_id')->nullable()->constrained('sites')->nullOnDelete();
            // Copies of the current version, for the list and its search.
            $table->string('name', 80);
            $table->string('summary', 160);
            $table->text('description');
            $table->string('category', 20)->index();
            $table->string('publisher', 60);
            $table->string('cms_version', 32);
            $table->json('modules');
            $table->string('trigger_key', 120);
            $table->json('actions');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('verified_version')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('installs')->default(0);
            $table->timestamp('published_at');
            $table->timestamp('version_published_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->string('hidden_reason', 300)->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['installs', 'published_at']);
            $table->index('published_at');
        });

        Schema::create('automation_market_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained('automation_market_listings')->cascadeOnDelete();
            $table->foreignUlid('site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 80);
            $table->string('summary', 160);
            $table->text('description');
            $table->string('category', 20);
            $table->string('publisher', 60);
            $table->string('cms_version', 32);
            $table->json('modules');
            // Text, not JSON: the graph is served as it came ({} stays {}).
            $table->longText('graph');
            $table->char('content_hash', 64);
            // The steps alone, without texts around them, names and positions: finds a hidden flow again.
            $table->char('graph_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['listing_id', 'version']);
            $table->index(['site_id', 'created_at']);
        });

        Schema::create('automation_market_installs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained('automation_market_listings')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestamp('created_at');
            $table->unique(['listing_id', 'site_id']);
        });

        Schema::create('automation_market_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained('automation_market_listings')->cascadeOnDelete();
            $table->foreignUlid('site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->string('reason', 20);
            $table->string('note', 500)->nullable();
            // Set while the report is open: one open report per site and listing.
            $table->string('open_key', 60)->nullable()->unique();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['listing_id', 'closed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_market_reports');
        Schema::dropIfExists('automation_market_installs');
        Schema::dropIfExists('automation_market_versions');
        Schema::dropIfExists('automation_market_listings');
        Schema::dropIfExists('automation_market_sites');
    }
};
