<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provider keys, the daily spend cap and the ledger of the paid SEO measurements
 * (docs/modules/seo-pro.md).
 *
 * MySQL has no transaction around these statements: each step looks first, so a migration that
 * stopped halfway can simply run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seo_pro_settings')) {
            Schema::create('seo_pro_settings', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->decimal('daily_cap_usd', 8, 2)->default(5);
                $table->decimal('site_daily_cap_usd', 8, 2)->default(1);
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('seo_pro_settings', 'site_daily_cap_usd')) {
            Schema::table('seo_pro_settings', fn (Blueprint $table) => $table->decimal('site_daily_cap_usd', 8, 2)->default(1));
        }
        // The one row is also the lock of the ledger (SeoProLedger), so it has to exist.
        DB::table('seo_pro_settings')->insertOrIgnore(['id' => 1, 'daily_cap_usd' => 5, 'site_daily_cap_usd' => 1, 'created_at' => now(), 'updated_at' => now()]);

        if (! Schema::hasTable('seo_pro_providers')) {
            Schema::create('seo_pro_providers', function (Blueprint $table): void {
                $table->string('slug', 16)->primary();
                $table->boolean('enabled')->default(true);
                // Both encrypted by the model's casts.
                $table->text('login')->nullable();
                $table->text('secret')->nullable();
                $table->string('model', 80)->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->string('last_error', 64)->nullable();
                $table->timestamp('last_error_at')->nullable();
                $table->timestamps();
            });
        }

        // One row per measurement; the question itself is not kept, only its hash.
        if (! Schema::hasTable('seo_pro_calls')) {
            Schema::create('seo_pro_calls', function (Blueprint $table): void {
                $table->id();
                $table->foreignUlid('site_id');
                // Null once the id may be used again (failed call, or older than a day).
                $table->uuid('request_id')->nullable();
                $table->char('body_hash', 64);
                $table->string('kind', 16);
                $table->string('provider', 16);
                $table->string('state', 12);
                $table->unsignedInteger('credits');
                // Millionths of a US dollar: the estimate, then what the provider reported.
                $table->unsignedBigInteger('cost_micros');
                // Calendar of Europe/Istanbul.
                $table->char('month', 7);
                $table->date('day');
                $table->longText('answer')->nullable();
                $table->timestamp('running_until')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        $this->index(['site_id', 'request_id'], 'seo_pro_calls_request_unique', unique: true);
        $this->index(['site_id', 'month'], 'seo_pro_calls_site_month_index');
        $this->index(['month'], 'seo_pro_calls_month_index');
        $this->index(['day', 'site_id'], 'seo_pro_calls_day_index');
        $this->index(['created_at'], 'seo_pro_calls_created_index');
        if (Schema::getForeignKeys('seo_pro_calls') === []) {
            Schema::table('seo_pro_calls', fn (Blueprint $table) => $table->foreign('site_id', 'seo_pro_calls_site_fk')->references('id')->on('sites')->cascadeOnDelete());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_pro_calls');
        Schema::dropIfExists('seo_pro_providers');
        Schema::dropIfExists('seo_pro_settings');
    }

    /** @param  list<string>  $columns */
    private function index(array $columns, string $name, bool $unique = false): void
    {
        if (! Schema::hasIndex('seo_pro_calls', $name)) {
            Schema::table('seo_pro_calls', fn (Blueprint $table) => $unique ? $table->unique($columns, $name) : $table->index($columns, $name));
        }
    }
};
