<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Three levels of the mobile app with the owner's prices (TRY, without VAT); a site has at most
 * one of them. Internal: sites are not offered them before the apps are ready
 * (docs/modules/site-packages.md).
 */
return new class extends Migration
{
    private const GROUP = 'mobil-uygulama';

    /** slug => [name, description, setup, setup is a "from" price, yearly, 1 = the module switches are on] */
    private const LEVELS = [
        'mobil-standart' => ['Mobil Uygulama Standart', 'Sitenin mobil uygulaması ve toplu uygulama bildirimleri. Fiyat KDV hariç.', '15000.00', false, '14900.00', 0],
        'mobil-premium' => ['Mobil Uygulama Premium Native', 'Uygulama görünümü ayarları ve kişiye özel bildirimler de açılır. Fiyat KDV hariç.', '40000.00', false, '39900.00', 1],
        'mobil-native' => ['Tamamen Native Mobil Uygulama', 'Markaya özel yazılan native uygulama. Kurulum tutarı sözleşmede belirlenir. Fiyat KDV hariç.', '350000.00', true, '75000.00', 1],
    ];

    public function up(): void
    {
        foreach (self::LEVELS as $slug => [$name, $description, $setup, $from, $yearly, $on]) {
            if (DB::table('site_addons')->where('slug', $slug)->exists()) {
                continue;
            }

            DB::table('site_addons')->insert([
                'id' => (string) Str::ulid(),
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'modules' => (string) json_encode(['app-notifications', 'mobile-app']),
                'limits' => '{}',
                'module_limits' => (string) json_encode(['app-notifications' => ['personal' => $on], 'mobile-app' => ['appearance' => $on]]),
                'price_setup' => $setup,
                'price_setup_from' => $from,
                'price_monthly' => null,
                'price_yearly' => $yearly,
                'currency' => 'TRY',
                'exclusive_group' => self::GROUP,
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
            ->whereIn('slug', array_keys(self::LEVELS))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('site_agreement_addons')
                ->whereColumn('site_agreement_addons.site_addon_id', 'site_addons.id'))
            ->delete();
    }
};
