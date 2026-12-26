<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Worker of the site assistant (docs/modules/site-assistant.md): its settings, off by default, and one
 * row per run with tokens and money. What was written or read in a run is not stored.
 */
return new class extends Migration
{
    private const COLUMNS = ['worker_enabled', 'model', 'monthly_cap_usd', 'site_cap_usd', 'request_cap_usd'];

    public function up(): void
    {
        // MySQL has no transaction around these: each step looks first, so a halted run can start again.
        $missing = array_diff(self::COLUMNS, Schema::getColumnListing('site_assistant_settings'));
        if ($missing !== []) {
            Schema::table('site_assistant_settings', function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column) {
                    match ($column) {
                        'worker_enabled' => $table->boolean($column)->default(false),
                        // Null = the default of AssistantModels.
                        'model' => $table->string($column, 64)->nullable(),
                        'monthly_cap_usd' => $table->decimal($column, 6, 2)->default(50),
                        'site_cap_usd' => $table->decimal($column, 6, 2)->default(5),
                        'request_cap_usd' => $table->decimal($column, 6, 2)->default(1),
                    };
                }
            });
        }
        // The one row is also the lock of the ledger (AssistantLedger), so it has to exist.
        DB::table('site_assistant_settings')->insertOrIgnore(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        if (! Schema::hasTable('site_assistant_runs')) {
            Schema::create('site_assistant_runs', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                // No foreign key: money that was spent stays counted when a site is deleted.
                $table->ulid('site_id');
                $table->string('request', 26);
                $table->string('source', 8);
                // Number of the sample request, measuring only.
                $table->unsignedTinyInteger('sample')->nullable();
                $table->string('model', 64);
                $table->string('instructions', 24);
                $table->string('state', 8);
                // Calendar month in UTC, as the provider bills.
                $table->char('month', 7);
                $table->unsignedSmallInteger('model_calls')->default(0);
                $table->unsignedSmallInteger('tool_calls')->default(0);
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('cache_write_tokens')->default(0);
                $table->unsignedInteger('cache_read_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                // Millionths of a US dollar: known cost, and the worst case of the call on its way.
                $table->unsignedBigInteger('cost_micros')->default(0);
                $table->unsignedBigInteger('reserved_micros')->default(0);
                $table->string('result', 16)->nullable();
                $table->string('reason', 48)->nullable();
                $table->timestamp('running_until')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->index('month', 'site_assistant_runs_month_index');
                $table->index(['site_id', 'request'], 'site_assistant_runs_request_index');
                $table->index(['state', 'running_until'], 'site_assistant_runs_state_index');
                $table->index('started_at', 'site_assistant_runs_started_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_assistant_runs');
        $present = array_values(array_intersect(self::COLUMNS, Schema::getColumnListing('site_assistant_settings')));
        if ($present !== []) {
            Schema::table('site_assistant_settings', static fn (Blueprint $table) => $table->dropColumn($present));
        }
    }
};
