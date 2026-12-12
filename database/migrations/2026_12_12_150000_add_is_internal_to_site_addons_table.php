<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Built for one customer or sector; a site admin should not see them in the store. */
    private const INTERNAL = ['otocore', 'adana-tb-fiyatlari'];

    /** slug => [seeded text, shorter text]; a text edited since then is left alone. */
    private const DESCRIPTIONS = [
        'ek-urun' => ['Her adet 500 ürün daha açar (katalog ve satıştaki ürün sınırı birlikte artar).', 'Her adet 500 ürün daha açar.'],
        'b2b-bayi' => ['Bayi girişi, bayi fiyatları ve hızlı satış. E-ticaret modülü gerekir.', 'Bayi girişi ve bayi fiyatları. E-ticaret gerekir.'],
        'e-fatura' => ['Siparişten e-Fatura / e-Arşiv. E-ticaret modülü gerekir.', 'Siparişten e-Fatura. E-ticaret gerekir.'],
        'abonelik' => ['Tekrarlayan satış ve abonelik e-postaları. E-ticaret modülü gerekir.', 'Tekrarlayan satış. E-ticaret gerekir.'],
        'pazar-yeri' => ['Pazar yeri entegrasyonu, XML dışa aktarma ve reklam ürün akışları.', 'Pazar yeri ve reklam ürün akışları.'],
        'yerel-seo-ai' => ['İl ve ilçe sayfaları için yapay zekâ destekli içerik.', 'İl ve ilçe sayfaları için yapay zekâ içeriği.'],
        'isletme-tarama' => ['Google Haritalar işletme taraması; kredisi ayrıca tanımlanır.', 'Google Haritalar taraması. Kredisi ayrıdır.'],
    ];

    public function up(): void
    {
        Schema::table('site_addons', function (Blueprint $table): void {
            $table->boolean('is_internal')->default(false)->after('currency');
        });

        DB::table('site_addons')->whereIn('slug', self::INTERNAL)->update(['is_internal' => true]);
        foreach (self::DESCRIPTIONS as $slug => [$from, $to]) {
            DB::table('site_addons')->where('slug', $slug)->where('description', $from)->update(['description' => $to]);
        }
    }

    public function down(): void
    {
        foreach (self::DESCRIPTIONS as $slug => [$from, $to]) {
            DB::table('site_addons')->where('slug', $slug)->where('description', $to)->update(['description' => $from]);
        }
        Schema::table('site_addons', function (Blueprint $table): void {
            $table->dropColumn('is_internal');
        });
    }
};
