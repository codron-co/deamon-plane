<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Facebook Login connection that reads whether a site's Instagram account is live (docs/modules/instagram-live.md). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instagram_live_settings')) {
            Schema::create('instagram_live_settings', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->string('app_id', 64)->nullable();
                // Encrypted by the model's cast.
                $table->text('app_secret')->nullable();
                // Off until Meta approves the permissions: only sites with `allowed_at` may connect.
                $table->boolean('open_to_all')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('instagram_live_connections')) {
            Schema::create('instagram_live_connections', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('site_id')->unique()->constrained('sites')->cascadeOnDelete();
                $table->timestamp('allowed_at')->nullable();
                $table->string('state', 12)->default('none');
                $table->string('page_id', 64)->nullable();
                $table->string('ig_user_id', 64)->nullable();
                $table->string('username', 120)->nullable();
                // App-scoped id of the person who logged in; Meta names it in its callbacks.
                $table->string('fb_user_id', 64)->nullable()->index();
                // Encrypted by the model's cast; null as soon as the connection ends.
                $table->text('access_token')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('lost_at')->nullable();
                $table->string('lost_reason', 40)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_live_connections');
        Schema::dropIfExists('instagram_live_settings');
    }
};
