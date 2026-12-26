<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site assistant (docs/modules/site-assistant.md): the choice per site, how its push ended, and
 * the stop for all sites. Off everywhere until a Super Admin opens a site.
 */
return new class extends Migration
{
    private const COLUMNS = ['assistant_enabled', 'assistant_revision', 'assistant_pushed_revision', 'assistant_push_error', 'assistant_waiting_at', 'assistant_signals', 'assistant_misses', 'assistant_retry_at'];

    public function up(): void
    {
        if (! Schema::hasTable('site_assistant_settings')) {
            Schema::create('site_assistant_settings', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->boolean('stopped')->default(false);
                $table->timestamps();
            });
        }

        // MySQL has no transaction around these: each step looks first, so a halted run can start again.
        $missing = array_diff(self::COLUMNS, Schema::getColumnListing('sites'));
        if ($missing !== []) {
            Schema::table('sites', function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column) {
                    match ($column) {
                        'assistant_enabled' => $table->boolean($column)->default(false),
                        // Grows with every change; the CMS refuses an older "on".
                        'assistant_revision' => $table->unsignedInteger($column)->default(0),
                        'assistant_pushed_revision' => $table->unsignedInteger($column)->nullable(),
                        'assistant_push_error' => $table->string($column, 64)->nullable(),
                        'assistant_waiting_at' => $table->timestamp($column)->nullable(),
                        // Grows with every signal: the mark is only taken off when none came since the question.
                        'assistant_signals' => $table->unsignedInteger($column)->default(0),
                        // Failed questions in a row, and when the site is asked again.
                        'assistant_misses' => $table->unsignedSmallInteger($column)->default(0),
                        'assistant_retry_at' => $table->timestamp($column)->nullable(),
                    };
                }
            });
        }
    }

    public function down(): void
    {
        $present = array_values(array_intersect(self::COLUMNS, Schema::getColumnListing('sites')));
        if ($present !== []) {
            Schema::table('sites', static fn (Blueprint $table) => $table->dropColumn($present));
        }
        Schema::dropIfExists('site_assistant_settings');
    }
};
