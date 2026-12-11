<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One platform-wide list of trusted agent IPs (operator's office, servers),
     * pushed to every CMS over the signed agent. Per-site columns say which list
     * the site accepted last (hash of the IPs) and why the last push failed.
     */
    public function up(): void
    {
        Schema::create('trusted_agent_ip_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Always 1: the unique index keeps the table to one row.
            $table->unsignedTinyInteger('singleton')->default(1)->unique();
            // [{ip, label}], labels stay in Plane; only the IPs are pushed.
            $table->json('entries');
            $table->char('ips_hash', 64);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_pushed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('sites', function (Blueprint $table): void {
            $table->char('trusted_ips_pushed_hash', 64)->nullable();
            $table->timestamp('trusted_ips_pushed_at')->nullable();
            $table->timestamp('trusted_ips_push_failed_at')->nullable();
            $table->string('trusted_ips_push_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn([
                'trusted_ips_pushed_hash',
                'trusted_ips_pushed_at',
                'trusted_ips_push_failed_at',
                'trusted_ips_push_error',
            ]);
        });

        Schema::dropIfExists('trusted_agent_ip_settings');
    }
};
