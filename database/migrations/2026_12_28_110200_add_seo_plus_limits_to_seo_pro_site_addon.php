<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deamon SEO Pro opens SEO+ but named none of its limits, so the CMS fell back to 90 days of
 * history and 10 page inspections a day. Adds the missing keys only; a value, price or name
 * that is there stays (docs/modules/seo-pro.md).
 *
 * The revision of the agreements grows with it, so the hourly reconcile sends the new limits.
 */
return new class extends Migration
{
    private const SLUG = 'seo-pro';

    private const MODULE = 'seo-plus';

    private const LIMITS = ['history_days' => 480, 'inspections_daily' => 200];

    /** Tells down() what up() added; nothing else reads it. */
    private const NOTE = 'seo_plus_limits_added';

    public function up(): void
    {
        if (! Schema::hasColumn('seo_pro_settings', self::NOTE)) {
            Schema::table('seo_pro_settings', function (Blueprint $table): void {
                $table->json(self::NOTE)->nullable();
            });
        }

        DB::transaction(function (): void {
            [$id, $limits] = $this->addon();
            if ($id === null) {
                return;
            }
            $added = array_diff_key(self::LIMITS, $limits[self::MODULE] ?? []);
            if ($added === []) {
                return;
            }
            $limits[self::MODULE] = ($limits[self::MODULE] ?? []) + $added;
            $this->save($id, $limits);
            DB::table('seo_pro_settings')->where('id', 1)->update([self::NOTE => json_encode($added)]);
        });
    }

    /** Takes back what up() added, unless somebody changed the value since. */
    public function down(): void
    {
        if (! Schema::hasColumn('seo_pro_settings', self::NOTE)) {
            return;
        }

        DB::transaction(function (): void {
            [$id, $limits] = $this->addon();
            $added = json_decode((string) DB::table('seo_pro_settings')->where('id', 1)->value(self::NOTE), true);
            if ($id === null || ! is_array($added)) {
                return;
            }
            $was = $limits;
            foreach ($added as $key => $value) {
                if (($limits[self::MODULE][$key] ?? null) === $value) {
                    unset($limits[self::MODULE][$key]);
                }
            }
            if (($limits[self::MODULE] ?? null) === []) {
                unset($limits[self::MODULE]);
            }
            if ($limits !== $was) {
                $this->save($id, $limits);
            }
        });
        Schema::table('seo_pro_settings', function (Blueprint $table): void {
            $table->dropColumn(self::NOTE);
        });
    }

    /** @return array{string|null, array<string, array<string, int|null>>} */
    private function addon(): array
    {
        $row = DB::table('site_addons')->where('slug', self::SLUG)->lockForUpdate()->first(['id', 'module_limits']);
        $limits = $row === null ? null : json_decode((string) $row->module_limits, true);

        return [$row === null ? null : (string) $row->id, is_array($limits) ? $limits : []];
    }

    /** @param  array<string, array<string, int|null>>  $limits */
    private function save(string $id, array $limits): void
    {
        DB::table('site_addons')->where('id', $id)->update(['module_limits' => json_encode((object) $limits), 'updated_at' => now()]);
        DB::table('site_agreements')->whereNotNull('site_package_id')
            ->whereIn('id', DB::table('site_agreement_addons')->where('site_addon_id', $id)->select('site_agreement_id'))
            ->increment('revision');
    }
};
