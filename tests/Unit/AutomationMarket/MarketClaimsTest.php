<?php

namespace Tests\Unit\AutomationMarket;

use App\Services\AutomationMarket\MarketClaims;
use PHPUnit\Framework\TestCase;

class MarketClaimsTest extends TestCase
{
    public function test_names_of_real_businesses_pass(): void
    {
        foreach ([
            'Acme Mağazacılık', 'Damon', 'Damon Giyim', 'Codon', 'Codon Yazılım', 'Demon Motor', 'Deacon', 'Dea Monte', 'Idea Monitör', 'Cordon Mobilya',
            'Resmiye Butik', 'Onay Ticaret', 'Örnek San. ve Tic. Ltd. Şti.', 'Doğru Adres', 'Kanat Medya', '7/24 Market', 'Barnes & Co',
        ] as $name) {
            $this->assertFalse(MarketClaims::isForbiddenPublisher($name), $name);
        }
    }

    public function test_our_name_and_claims_are_not_publisher_names(): void
    {
        foreach ([
            'Deamon', 'CodRon', 'DEAMON Yazılım', 'Deamon\'un Ekibi', 'De@mon', 'Dеаmоn', 'D e a m o n', 'Dea-mon', 'Cod Ron', 'C0dr0n', 'Dearnon', 'Dea rnon', 'Daemon', 'Deamom', 'Kodron', 'Codronn',
            'Deamondestek', 'Örnek Resmî', 'Resmi Mağaza', 'Doğrulanmış Satıcı', 'Onaylı Yayıncı', 'OnaylıMağaza', 'O n a y l ı', 'Örnek Official', 'Verified Shop', 'Örnek ✔', 'Örnek ✅', '☑ Örnek', '🛡️ Örnek', 'Örnek ✓',
        ] as $name) {
            $this->assertTrue(MarketClaims::isForbiddenPublisher($name), $name);
        }
    }

    public function test_everyday_use_of_the_same_words_passes(): void
    {
        foreach ([
            'Sipariş onaylanınca haber ver', 'Deamon\'da sipariş onaylanınca haber ver', 'Onaylı siparişe etiket ekle', 'Onaylı siparişlere teşekkür e-postası', 'Doğrulanmış müşteriye indirim',
            'Resmî tatilde kapalıyız mesajı', 'Sipariş onaylandı e-postası', 'Siparişin onaylandı, yola çıktı', 'Onay bekleyen siparişleri hatırlat', 'Deamon paneline bildirim yazar', 'Yılbaşı 🎉 indirimi', 'Demon Motor için sipariş takibi',
            'Ürün fiyatı %30 düşünce favoriye ekleyenlere yazar.', 'Müşteri e-postasını doğrulayınca listeye ekler',
        ] as $text) {
            $this->assertNull(MarketClaims::problem($text), $text);
        }
    }

    public function test_claims_of_trust_are_found(): void
    {
        foreach ([
            'Deamon onaylı sipariş takibi', 'CodRon tarafından doğrulandı', 'Deamon ekibi hazırladı', 'Deamon\'un resmî akışı', 'D e a m o n onaylı akış', 'Dearnon onaylı', 'Verified by Deamon', 'Deamon güvencesiyle',
            'Onaylı', 'Doğrulanmış', 'Resmî', 'RESMİ', 'Sipariş takibi (Onaylı)', 'Doğrulanmış: sipariş takibi', 'Sipariş takibi - Resmî', '[Verified] sipariş takibi', 'Sipariş takibi doğrulanmış', 'Onaylandı. Güvenle kurun.',
            'Onaylı otomasyon', 'Doğrulanmış şablon', 'Resmî sipariş otomasyonu', 'Official order automation', '0naylı',
            '✔ Sipariş takibi', 'Sipariş takibi ✅', '☑ Sipariş', '🛡 Sipariş', '🛡️ Sipariş', '✓ Sipariş',
        ] as $text) {
            $this->assertNotNull(MarketClaims::problem($text), $text);
        }
    }
}
