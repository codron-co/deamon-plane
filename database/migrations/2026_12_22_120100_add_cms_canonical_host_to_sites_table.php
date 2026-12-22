<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host the CMS itself sends the primary to (its canonical_host), read from a
 * no-follow GET on https://<primary>/ (SiteCanonicalCheck). When it differs from Plane's
 * primary, Plane writes no redirect routers for the site: Traefik www.x → x against a
 * CMS x → www.x would loop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            if (! Schema::hasColumn('sites', 'cms_canonical_host')) {
                $table->string('cms_canonical_host')->nullable();
            }
            if (! Schema::hasColumn('sites', 'cms_canonical_checked_at')) {
                $table->timestamp('cms_canonical_checked_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            foreach (['cms_canonical_host', 'cms_canonical_checked_at'] as $column) {
                if (Schema::hasColumn('sites', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
