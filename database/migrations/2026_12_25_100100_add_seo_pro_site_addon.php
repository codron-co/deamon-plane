<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The add-on "Deamon SEO Pro" with the owner's prices (TRY, without VAT). Internal: sites are not
 * offered it until the owner opens it (docs/modules/seo-pro.md).
 */
return new class extends Migration
{
    private const SLUG = 'seo-pro';

    public function up(): void
    {
        if (DB::table('site_addons')->where('slug', self::SLUG)->exists()) {
            return;
        }

        DB::table('site_addons')->insert([
            'id' => (string) Str::ulid(),
            'name' => 'Deamon SEO Pro',
            'slug' => self::SLUG,
            'description' => 'Google sıra takibi, harita görünürlüğü, backlink, anahtar kelime, yapay zekâ yanıtları ve sayfa hızı ölçümü. Deamon SEO+ dahildir. Fiyat KDV hariç.',
            'modules' => (string) json_encode(['seo-plus', self::SLUG]),
            'limits' => '{}',
            'module_limits' => (string) json_encode([self::SLUG => ['credits_monthly' => 500, 'keywords' => 50, 'ai_questions' => 10, 'map_keywords' => 5]]),
            'price_monthly' => '1490.00',
            'price_yearly' => '14900.00',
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
