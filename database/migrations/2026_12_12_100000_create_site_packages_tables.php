<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Site packages: what each customer site may use (modules and limits), the paid
 * add-ons on top and one agreement per site. See docs/modules/site-packages.md.
 *
 * The starting catalog is written only into empty tables and carries no prices:
 * the owner sets them in the panel.
 */
return new class extends Migration
{
    /** Infrastructure every package has. */
    private const BASE = [
        'team-users', 'multilingual', 'search-integrations', 'schema', 'robots-txt', 'site-health', 'optimization',
        'comail', 'hostinger-mail', 'security-alerts', 'bot-shield', 'contact-forms', 'media', 'whatsapp-widget', 'contact-widget',
    ];

    private const ONE_PAGE = ['gallery', 'testimonials', 'references'];

    private const CORPORATE = [
        'pages', 'blog', 'faq', 'announcements', 'documents', 'services', 'projects', 'showcases', 'products',
        'catalog-downloads', 'catalog-submissions', 'careers', 'redirects', 'reports', 'instagram-feed',
    ];

    private const CORPORATE_PLUS = [
        'local-seo', 'appointments', 'dealer-network', 'mail', 'newsletter', 'stories', 'timeline', 'recipes',
        'market-flyers', 'xml-catalog-feed',
    ];

    private const COMMERCE = [
        'payments', 'commerce', 'shipping', 'commerce-mail', 'product_reviews', 'conversion-recovery', 'loyalty',
        'price-stock-alerts',
    ];

    public function up(): void
    {
        Schema::create('site_packages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('slug', 64)->unique();
            $table->text('description')->nullable();
            $table->boolean('all_modules')->default(false);
            $table->json('modules');
            // null = unlimited
            $table->unsignedInteger('page_limit')->nullable();
            $table->unsignedInteger('language_limit')->nullable();
            $table->unsignedInteger('product_limit')->nullable();
            $table->unsignedInteger('sellable_product_limit')->nullable();
            $table->unsignedInteger('blog_post_limit')->nullable();
            $table->unsignedInteger('form_limit')->nullable();
            $table->unsignedInteger('admin_limit')->nullable();
            $table->unsignedInteger('storage_mb')->nullable();
            // Optional limits of single modules, e.g. {"bot-shield": {"crawler_keys": 2}}; a null value is unlimited.
            $table->json('module_limits')->nullable();
            // null = no price set yet, never "free"
            $table->decimal('price_monthly', 12, 2)->nullable();
            $table->decimal('price_yearly', 12, 2)->nullable();
            $table->string('currency', 3)->default('TRY');
            $table->boolean('is_internal')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('site_addons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('slug', 64)->unique();
            $table->text('description')->nullable();
            $table->json('modules');
            // Limit increments per unit, e.g. {"languages": 1} or {"products": 500, "sellable_products": 500}.
            $table->json('limits');
            // Increments per unit for limits of single modules, same shape as on a package.
            $table->json('module_limits')->nullable();
            $table->decimal('price_monthly', 12, 2)->nullable();
            $table->decimal('price_yearly', 12, 2)->nullable();
            $table->string('currency', 3)->default('TRY');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('site_agreements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->unique()->constrained('sites')->cascadeOnDelete();
            // null = agreement removed; the row stays because `revision` must never go back.
            $table->foreignUlid('site_package_id')->nullable()->constrained('site_packages')->restrictOnDelete();
            $table->string('mode', 16)->default('observe');
            $table->string('period', 16)->default('monthly');
            $table->decimal('package_price', 12, 2)->nullable();
            $table->string('discount_type', 16)->default('none');
            $table->decimal('discount_value', 12, 2)->nullable();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->unsignedBigInteger('pushed_revision')->nullable();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamp('push_failed_at')->nullable();
            $table->string('push_error', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('site_agreement_addons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_agreement_id')->constrained('site_agreements')->cascadeOnDelete();
            $table->foreignUlid('site_addon_id')->constrained('site_addons')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['site_agreement_id', 'site_addon_id'], 'site_agreement_addons_unique');
        });

        $this->seedPackages();
        $this->seedAddons();
    }

    public function down(): void
    {
        Schema::dropIfExists('site_agreement_addons');
        Schema::dropIfExists('site_agreements');
        Schema::dropIfExists('site_addons');
        Schema::dropIfExists('site_packages');
    }

    private function seedPackages(): void
    {
        if (DB::table('site_packages')->exists()) {
            return;
        }

        $onePage = [...self::BASE, ...self::ONE_PAGE];
        $corporate = [...$onePage, ...self::CORPORATE];
        $plus = [...$corporate, ...self::CORPORATE_PLUS];
        $commerce = [...$plus, ...self::COMMERCE];

        // name, slug, description, modules (null = all), limits [pages, languages, products, sellable, blog, forms, admins, MB], internal
        $rows = [
            ['Tek Sayfa', 'tek-sayfa', 'Bölümlü tek ana sayfa; blog, ürün, hizmet ve proje sayfası yok.', $onePage, [1, 1, 0, 0, 0, 1, 1, 1024], false],
            ['Kurumsal', 'kurumsal', 'Çok sayfalı kurumsal site; blog, hizmetler, projeler ve satışsız ürün kataloğu.', $corporate, [15, 3, 100, 0, 100, 5, 3, 5 * 1024], false],
            ['Kurumsal+', 'kurumsal-plus', 'Büyük kurumsal site; randevu, bayi ağı, yerel SEO, e-bülten ve geniş katalog.', $plus, [50, 5, 1000, 0, null, 20, 10, 20 * 1024], false],
            ['E-ticaret', 'e-ticaret', 'Online satış; ödeme, kargo, sipariş e-postaları, yorumlar ve sadakat programı.', $commerce, [50, 5, 5000, 5000, null, 20, 10, 50 * 1024], false],
            ['Geliştirici', 'gelistirici', 'Dahili: geliştirme ve deneme siteleri, her şey açık.', null, array_fill(0, 8, null), true],
            ['Demo', 'demo', 'Dahili: demo siteleri, her şey açık.', null, array_fill(0, 8, null), true],
        ];

        foreach ($rows as $index => [$name, $slug, $description, $modules, $limits, $internal]) {
            DB::table('site_packages')->insert([
                'id' => (string) Str::ulid(),
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'all_modules' => $modules === null,
                'modules' => $this->moduleJson($modules ?? []),
                'page_limit' => $limits[0],
                'language_limit' => $limits[1],
                'product_limit' => $limits[2],
                'sellable_product_limit' => $limits[3],
                'blog_post_limit' => $limits[4],
                'form_limit' => $limits[5],
                'admin_limit' => $limits[6],
                'storage_mb' => $limits[7],
                'price_monthly' => null,
                'price_yearly' => null,
                'currency' => 'TRY',
                'is_internal' => $internal,
                'is_active' => true,
                'sort' => ($index + 1) * 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function seedAddons(): void
    {
        if (DB::table('site_addons')->exists()) {
            return;
        }

        $rows = [
            ['Ek Dil', 'ek-dil', 'Her adet bir dil daha açar.', [], ['languages' => 1]],
            ['Ek Sayfa', 'ek-sayfa', 'Her adet bir sayfa daha açar.', [], ['pages' => 1]],
            ['Ek Ürün', 'ek-urun', 'Her adet 500 ürün daha açar (katalog ve satıştaki ürün sınırı birlikte artar).', [], ['products' => 500, 'sellable_products' => 500]],
            ['Ek Depolama', 'ek-depolama', 'Her adet 10 GB medya alanı ekler.', [], ['storage_mb' => 10 * 1024]],
            ['Ek Kullanıcı', 'ek-kullanici', 'Her adet bir panel kullanıcısı daha açar.', [], ['admins' => 1]],
            ['B2B Bayi', 'b2b-bayi', 'Bayi girişi, bayi fiyatları ve hızlı satış. E-ticaret modülü gerekir.', ['b2b', 'pos'], []],
            ['E-Fatura', 'e-fatura', 'Siparişten e-Fatura / e-Arşiv. E-ticaret modülü gerekir.', ['einvoice'], []],
            ['Abonelik', 'abonelik', 'Tekrarlayan satış ve abonelik e-postaları. E-ticaret modülü gerekir.', ['subscriptions', 'subscriptions-mail'], []],
            ['Pazar Yeri', 'pazar-yeri', 'Pazar yeri entegrasyonu, XML dışa aktarma ve reklam ürün akışları.', ['marketplace', 'xml-export', 'marketing-feed-studio'], []],
            ['Oto Yedek Parça', 'oto-yedek-parca', 'Müşteri garajı ve tedarikçi XML kataloğu.', ['garage', 'xml-catalog-feed'], []],
            ['Yerel SEO AI', 'yerel-seo-ai', 'İl ve ilçe sayfaları için yapay zekâ destekli içerik.', ['local-seo', 'local-seo-ai', 'ai-integration'], []],
            ['OtoCore', 'otocore', 'OtoCore servis yazılımı bağlantısı.', ['otocore'], []],
            ['Adana TB Fiyatları', 'adana-tb-fiyatlari', 'Adana Ticaret Borsası günlük fiyatları.', ['adana-tb-prices'], []],
            ['Toplu Mail', 'toplu-mail', 'E-bülten ve toplu gönderim.', ['mail', 'newsletter', 'newsletter-pro'], []],
            ['Otomasyon', 'otomasyon', 'Olay bazlı otomatik işlemler.', ['automation'], []],
            ['İşletme Tarama', 'isletme-tarama', 'Google Haritalar işletme taraması; kredisi ayrıca tanımlanır.', ['scraping'], []],
        ];

        foreach ($rows as $index => [$name, $slug, $description, $modules, $limits]) {
            DB::table('site_addons')->insert([
                'id' => (string) Str::ulid(),
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'modules' => $this->moduleJson($modules),
                'limits' => json_encode($limits === [] ? new stdClass : $limits),
                'price_monthly' => null,
                'price_yearly' => null,
                'currency' => 'TRY',
                'is_active' => true,
                'sort' => ($index + 1) * 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @param  list<string>  $modules
     */
    private function moduleJson(array $modules): string
    {
        $modules = array_values(array_unique($modules));
        sort($modules);

        return (string) json_encode($modules);
    }
};
