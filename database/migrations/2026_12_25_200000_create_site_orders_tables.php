<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Self-service sites: an order that exists before its site, its payments and the settings (docs/modules/site-orders.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_order_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->text('webhook_secret')->nullable();
            $table->string('base_domain', 190)->default('sitehemen.com');
            $table->string('starter_theme_id', 100)->nullable();
            $table->json('theme_ids')->nullable();
            $table->json('package_ids')->nullable();
            $table->unsignedTinyInteger('vat_rate')->default(20);
            $table->string('support_email', 190)->nullable();
            $table->string('account_url', 255)->nullable();
            $table->unsignedBigInteger('cloudflare_setting_id')->nullable();
            $table->timestamps();
        });

        Schema::create('site_orders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('order_no', 64)->unique();
            $table->string('source', 16);
            $table->string('fingerprint', 64)->nullable();
            $table->string('customer_name', 160);
            $table->string('customer_email', 190);
            $table->string('customer_phone', 40)->nullable();
            $table->foreignUlid('site_package_id')->nullable()->constrained('site_packages')->nullOnDelete();
            $table->string('period', 16);
            // Net list price at the time of the order; `total` is what was paid, VAT included.
            $table->decimal('amount', 12, 2)->nullable();
            $table->unsignedTinyInteger('vat_rate')->default(0);
            $table->decimal('total', 12, 2)->nullable();
            $table->string('currency', 3)->default('TRY');
            $table->string('site_name', 160);
            $table->string('label', 40);
            $table->string('host', 253)->unique();
            $table->string('custom_domain', 253)->nullable();
            // What the cart asked for; the package decides the modules, the settings the theme.
            $table->string('requested_theme', 100)->nullable();
            $table->json('requested_modules')->nullable();
            $table->string('applied_theme', 100)->nullable();
            $table->string('theme_fallback', 32)->nullable();
            $table->string('status', 16)->index();
            $table->foreignUlid('site_id')->nullable()->unique()->constrained('sites')->nullOnDelete();
            $table->json('steps')->nullable();
            $table->timestamp('launched_at')->nullable();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable()->index();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('deletion_pending_at')->nullable();
            // True while the site is stopped because of this order, so only then a payment starts it.
            $table->boolean('stopped_site')->default(false);
            $table->text('access_error')->nullable();
            $table->timestamp('access_tried_at')->nullable();
            $table->json('notified')->nullable();
            $table->text('mail_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('site_order_payments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_order_id')->constrained('site_orders')->cascadeOnDelete();
            $table->string('payment_no', 64)->unique();
            $table->string('kind', 16);
            $table->string('source', 16);
            $table->string('period', 16);
            $table->decimal('total', 12, 2)->nullable();
            $table->string('currency', 3)->default('TRY');
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_order_payments');
        Schema::dropIfExists('site_orders');
        Schema::dropIfExists('site_order_settings');
    }
};
