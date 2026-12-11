<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scraping credits:
 * - free_period_start: the free buckets' own period key. A package change restarts the
 *   package period but not the free one, so refunds of free credits / businesses survive it.
 * - shortfall: what a late settle (after the stale sweep released the reservation) could
 *   not charge because the wallet ran short.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scraper_wallets', function (Blueprint $table) {
            $table->timestamp('free_period_start')->nullable()->after('period_end');
        });

        Schema::table('scraper_reservations', function (Blueprint $table) {
            $table->timestamp('free_period_start')->nullable()->after('period_start');
            $table->unsignedInteger('shortfall')->nullable()->after('refunded');
        });

        DB::table('scraper_wallets')->whereNull('free_period_start')->update(['free_period_start' => DB::raw('period_start')]);
        DB::table('scraper_reservations')->whereNull('free_period_start')->update(['free_period_start' => DB::raw('period_start')]);
    }

    public function down(): void
    {
        Schema::table('scraper_reservations', function (Blueprint $table) {
            $table->dropColumn(['free_period_start', 'shortfall']);
        });

        Schema::table('scraper_wallets', function (Blueprint $table) {
            $table->dropColumn('free_period_start');
        });
    }
};
