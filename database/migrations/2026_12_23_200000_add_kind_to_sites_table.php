<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `cms` = a Deamon site; `mail` = a customer who only buys corporate mail (no
 * Coolify app, database, theme or site agent). Site queries see `cms` only unless
 * they ask for more (CmsSitesScope).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('kind', 16)->default('cms')->index();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
