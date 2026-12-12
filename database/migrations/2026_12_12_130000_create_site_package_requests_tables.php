<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package and add-on requests of customer sites and their bank receipts
 * (docs/modules/site-packages.md, "Requests").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_package_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('reference', 16)->unique();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            // The site id while the request waits, null once it is decided: one waiting request per site.
            $table->ulid('open_site_id')->nullable()->unique();
            $table->string('status', 16)->default('open');
            $table->string('period', 16);
            // Names, quantities and prices as they were when the site asked.
            $table->foreignUlid('site_package_id')->nullable()->constrained('site_packages')->nullOnDelete();
            $table->string('package_slug', 64)->nullable();
            $table->string('package_name', 120)->nullable();
            $table->decimal('package_price', 12, 2)->nullable();
            $table->string('package_currency', 3)->nullable();
            $table->json('addons');
            // null = a price was missing, never zero
            $table->decimal('total', 18, 2)->nullable();
            $table->string('currency', 3)->default('TRY');
            $table->text('note')->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('receipt_name', 160)->nullable();
            $table->string('receipt_mime', 40)->nullable();
            $table->unsignedInteger('receipt_size')->nullable();
            $table->string('receipt_sha256', 64)->nullable();
            $table->timestamp('receipt_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['site_id', 'decided_at']);
            $table->index(['status', 'created_at']);
        });

        // Apart from the request, so no list ever loads a file. Base64 text: Laravel's binary() is a
        // 64 KB BLOB on MySQL, and the private disk of the Plane container is lost with each deploy.
        Schema::create('site_package_request_receipts', function (Blueprint $table) {
            $table->foreignUlid('site_package_request_id')->primary()->constrained('site_package_requests')->cascadeOnDelete();
            $table->longText('content');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_package_request_receipts');
        Schema::dropIfExists('site_package_requests');
    }
};
