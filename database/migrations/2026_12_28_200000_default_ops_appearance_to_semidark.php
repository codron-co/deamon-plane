<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Semi-dark is the default of the Deamon admin UI. 'dark' was the old column default, so a stored
 * 'dark' says nothing about a choice: those users move to the new default once and can switch back
 * from the header. 'light' and 'semidark' were always picked by hand and stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('appearance', 16)->default('semidark')->change();
        });

        DB::table('users')->where('appearance', 'dark')->update(['appearance' => 'semidark']);
    }

    public function down(): void
    {
        // 'system' does not exist in the previous version.
        DB::table('users')->where('appearance', 'system')->update(['appearance' => 'dark']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('appearance', 16)->default('dark')->change();
        });
    }
};
