<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The add-on "Deamon SEO+" with the owner's prices (TRY, without VAT). Internal: sites are
 * not offered it before the CMS module is live (docs/modules/search-console.md).
 */
return new class extends Migration
{
    private const SLUG = 'seo-plus';

    public function up(): void
    {
        if (DB::table('site_addons')->where('slug', self::SLUG)->exists()) {
            return;
        }

        DB::table('site_addons')->insert([
            'id' => (string) Str::ulid(),
            'name' => 'Deamon SEO+',
            'slug' => self::SLUG,
            'description' => 'Google arama verisi, GEO Hazırlık Puanı ve yayın öncesi SEO kontrolü. Fiyat KDV hariç.',
            'modules' => (string) json_encode([self::SLUG]),
            'limits' => '{}',
            'module_limits' => (string) json_encode([self::SLUG => ['history_days' => 480, 'inspections_daily' => 50]]),
            'price_monthly' => '490.00',
            'price_yearly' => '4900.00',
            'currency' => 'TRY',
            'is_internal' => true,
            'is_active' => true,
            'sort' => (int) DB::table('site_addons')->max('sort') + 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** An add-on in use stays: agreements point at it. */
    public function down(): void
    {
        DB::table('site_addons')
            ->where('slug', self::SLUG)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('site_agreement_addons')
                ->whereColumn('site_agreement_addons.site_addon_id', 'site_addons.id'))
            ->delete();
    }
};
