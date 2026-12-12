<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_agreements', function (Blueprint $table) {
            // Hash of the Plane address and site id the CMS accepted last; null = it holds none.
            $table->string('pushed_connection', 64)->nullable()->after('pushed_at');
        });
    }

    public function down(): void
    {
        Schema::table('site_agreements', function (Blueprint $table) {
            $table->dropColumn('pushed_connection');
        });
    }
};
