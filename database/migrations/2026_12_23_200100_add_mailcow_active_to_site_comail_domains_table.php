<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the domain is switched on in mailcow. Plane's own domains always are; an
 * adopted one keeps the state it had, and nothing but ComailDomainProvisioner::setActive()
 * may switch it on (an active domain without mailboxes rejects its mail for good).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_comail_domains', function (Blueprint $table): void {
            $table->boolean('mailcow_active')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('site_comail_domains', function (Blueprint $table): void {
            $table->dropColumn('mailcow_active');
        });
    }
};
