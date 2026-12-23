<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who signs in on the customer host: one row per person (e-mail) with one password, and one
 * access row per customer that person manages. Only hashes of invite and reset tokens are stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_managers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('email', 190)->unique();
            $table->string('name', 160)->nullable();
            $table->string('password')->nullable();
            $table->char('reset_token_hash', 64)->nullable()->unique();
            $table->dateTime('reset_expires_at')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mail_manager_accesses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('mail_manager_id')->constrained('mail_managers')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained('sites')->cascadeOnDelete();
            $table->char('invite_token_hash', 64)->nullable()->unique();
            $table->dateTime('invite_expires_at')->nullable();
            $table->string('invited_by', 190)->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->json('favorites')->nullable();
            $table->timestamps();
            $table->unique(['mail_manager_id', 'site_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_manager_accesses');
        Schema::dropIfExists('mail_managers');
    }
};
