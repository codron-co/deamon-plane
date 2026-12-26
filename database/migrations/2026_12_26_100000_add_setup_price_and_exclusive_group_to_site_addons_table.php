<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time setup fee of an add-on, what a site agreed to pay for it, and groups of add-ons
 * a site may have only one of (docs/modules/site-packages.md, "Setup fee" and "One of a group").
 */
return new class extends Migration
{
    /** Column by column: MySQL keeps the ones added before a failure, so a second run goes on. */
    public function up(): void
    {
        foreach ([
            // null = no setup fee, or none set yet
            'price_setup' => fn (Blueprint $table) => $table->decimal('price_setup', 12, 2)->nullable()->after('module_limits'),
            // true = the price is "from": the amount is agreed per site
            'price_setup_from' => fn (Blueprint $table) => $table->boolean('price_setup_from')->default(false)->after('price_setup'),
            'exclusive_group' => fn (Blueprint $table) => $table->string('exclusive_group', 64)->nullable()->after('currency'),
        ] as $column => $add) {
            if (! Schema::hasColumn('site_addons', $column)) {
                Schema::table('site_addons', $add);
            }
        }

        if (! Schema::hasColumn('site_agreement_addons', 'setup_price')) {
            // null = the list price, or "not agreed yet" when the list price is a "from" price
            Schema::table('site_agreement_addons', fn (Blueprint $table) => $table->decimal('setup_price', 12, 2)->nullable()->after('unit_price'));
        }
    }

    public function down(): void
    {
        Schema::table('site_agreement_addons', fn (Blueprint $table) => $table->dropColumn('setup_price'));
        Schema::table('site_addons', fn (Blueprint $table) => $table->dropColumn(['price_setup', 'price_setup_from', 'exclusive_group']));
    }
};
