<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Queued ranks, the second credit pool and the dollar rate of the paid SEO measurements
 * (docs/modules/seo-pro.md). Each step looks first, so it can simply run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seo_pro_calls', 'pool')) {
            Schema::table('seo_pro_calls', function (Blueprint $table): void {
                $table->string('pool', 8)->default('general')->after('credits');
            });
        }
        // The provider's id of a queued task; the answer is fetched with it.
        if (! Schema::hasColumn('seo_pro_calls', 'task_id')) {
            Schema::table('seo_pro_calls', function (Blueprint $table): void {
                $table->string('task_id', 64)->nullable()->after('state');
            });
        }
        // TRY for one US dollar, typed in by the owner; null = no profit is worked out.
        if (! Schema::hasColumn('seo_pro_settings', 'usd_try_rate')) {
            Schema::table('seo_pro_settings', function (Blueprint $table): void {
                $table->decimal('usd_try_rate', 10, 4)->nullable()->after('site_daily_cap_usd');
            });
        }
    }

    public function down(): void
    {
        foreach (['seo_pro_calls' => ['pool', 'task_id'], 'seo_pro_settings' => ['usd_try_rate']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
                }
            }
        }
    }
};
