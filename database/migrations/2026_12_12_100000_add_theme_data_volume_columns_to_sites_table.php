<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An existing site gets the theme-data volume empty, on the deploy after it was
     * added. `pending_at` = the volume is added and still has to be filled once;
     * `fill_error` = why that did not happen, or which themes have no source.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->timestamp('theme_data_fill_pending_at')->nullable();
            $table->timestamp('theme_data_filled_at')->nullable();
            $table->string('theme_data_fill_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['theme_data_fill_pending_at', 'theme_data_filled_at', 'theme_data_fill_error']);
        });
    }
};
