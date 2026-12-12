<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bot shield mode Plane asked for last (off | observe | enforce | auto; null = never)
     * and how the push to the CMS ended. See docs/modules/bot-shield.md.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('bot_shield_mode', 16)->nullable();
            $table->timestamp('bot_shield_pushed_at')->nullable();
            $table->timestamp('bot_shield_push_failed_at')->nullable();
            $table->string('bot_shield_push_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['bot_shield_mode', 'bot_shield_pushed_at', 'bot_shield_push_failed_at', 'bot_shield_push_error']);
        });
    }
};
