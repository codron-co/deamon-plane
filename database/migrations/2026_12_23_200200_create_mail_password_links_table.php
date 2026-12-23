<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time "set your mailbox password" links (docs/modules/mail-customers.md). One row per
 * mailbox, so a new link always replaces the old one. Only the token's hash is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_password_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->string('address', 320)->unique();
            $table->char('token_hash', 64)->unique();
            $table->string('created_by', 190)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_password_links');
    }
};
