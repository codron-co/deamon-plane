<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every host of a site other than the primary answers with a 301 to the primary
 * (Traefik redirect router, DockerImageLabels). The flag lets an operator keep one
 * extra host serving the site as-is. Default on: a duplicate site on two hosts got the
 * Beyazoğlu Google Ads account suspended for "cloaking" (2026-12).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('site_domains', 'redirect_to_primary')) {
            return;
        }

        Schema::table('site_domains', function (Blueprint $table): void {
            $table->boolean('redirect_to_primary')->default(true)->after('is_temporary');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('site_domains', 'redirect_to_primary')) {
            return;
        }

        Schema::table('site_domains', function (Blueprint $table): void {
            $table->dropColumn('redirect_to_primary');
        });
    }
};
