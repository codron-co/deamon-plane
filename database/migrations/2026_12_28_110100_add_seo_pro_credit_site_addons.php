<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * More measurement credits on top of Deamon SEO Pro, one pair per pool, with the owner's monthly
 * prices (TRY, without VAT; no yearly price yet). Internal: sites are not offered them
 * (docs/modules/seo-pro.md). They open no module: without SEO Pro the credits cannot be used.
 */
return new class extends Migration
{
    /** slug => [name, description, key of the pool, credits, monthly] */
    private const PACKS = [
        'seo-pro-hak-500' => ['SEO Pro Ek Hak 500', 'Kuyruklu sıra, harita, backlink, kelime ve yapay zekâ yanıtı ölçümleri için ayda 500 ek hak. Deamon SEO Pro gerekir. Fiyat KDV hariç.', 'credits_monthly', 500, '590.00'],
        'seo-pro-hak-2000' => ['SEO Pro Ek Hak 2.000', 'Kuyruklu sıra, harita, backlink, kelime ve yapay zekâ yanıtı ölçümleri için ayda 2.000 ek hak. Deamon SEO Pro gerekir. Fiyat KDV hariç.', 'credits_monthly', 2000, '1990.00'],
        'seo-pro-hizli-150' => ['SEO Pro Hızlı Hak 150', 'Sonucu hemen gelen hızlı sıra ölçümü için ayda 150 hak. Deamon SEO Pro gerekir. Fiyat KDV hariç.', 'live_credits_monthly', 150, '590.00'],
        'seo-pro-hizli-600' => ['SEO Pro Hızlı Hak 600', 'Sonucu hemen gelen hızlı sıra ölçümü için ayda 600 hak. Deamon SEO Pro gerekir. Fiyat KDV hariç.', 'live_credits_monthly', 600, '1990.00'],
    ];

    public function up(): void
    {
        foreach (self::PACKS as $slug => [$name, $description, $key, $credits, $monthly]) {
            if (DB::table('site_addons')->where('slug', $slug)->exists()) {
                continue;
            }

            DB::table('site_addons')->insert([
                'id' => (string) Str::ulid(),
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'modules' => '[]',
                'limits' => '{}',
                'module_limits' => (string) json_encode(['seo-pro' => [$key => $credits]]),
                'price_monthly' => $monthly,
                'price_yearly' => null,
                'currency' => 'TRY',
                'is_internal' => true,
                'is_active' => true,
                'sort' => (int) DB::table('site_addons')->max('sort') + 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** An add-on in use stays: agreements point at it. */
    public function down(): void
    {
        DB::table('site_addons')
            ->whereIn('slug', array_keys(self::PACKS))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('site_agreement_addons')
                ->whereColumn('site_agreement_addons.site_addon_id', 'site_addons.id'))
            ->delete();
    }
};
