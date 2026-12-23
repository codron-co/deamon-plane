<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part of the session stamp: a new value signs the person out everywhere. Needed for people who
 * sign in with their mailbox password, which Plane does not store.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_managers', function (Blueprint $table): void {
            $table->string('session_key', 40)->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('mail_managers', function (Blueprint $table): void {
            $table->dropColumn('session_key');
        });
    }
};
