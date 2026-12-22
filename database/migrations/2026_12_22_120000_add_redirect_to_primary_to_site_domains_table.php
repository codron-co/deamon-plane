<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every host of a site other than the primary answers with a 301 to the primary
 * (Traefik redirect router, DockerImageLabels). The flag lets an operator keep one
 * extra host serving the site as-is. Default on: a duplicate site on two hosts got the
 * Beyazoğlu Google Ads account suspended for "cloaking" (2026-12).
 *
 * Existing extra hosts (not www) start off: turning each on is an operator decision per
 * site (rollout in docs/modules/domain-redirects.md). Existing www rows and every host
 * added from now on start on.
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

        DB::table('site_domains')
            ->where('is_primary', false)
            ->where('is_www', false)
            ->where('domain', 'not like', 'www.%')
            ->update(['redirect_to_primary' => false]);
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
