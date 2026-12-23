<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The one Google Search Console connection of Plane (docs/modules/search-console.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_console_settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('client_id', 255)->nullable();
            // Encrypted by the model's casts.
            $table->text('client_secret')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('access_token_expires_at')->nullable();
            $table->string('account_email', 255)->nullable();
            $table->timestamp('connected_at')->nullable();
            // Google refused the stored connection; only a new connection (or client secret) helps.
            $table->timestamp('broken_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_console_settings');
    }
};
