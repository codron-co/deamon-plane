<?php

namespace Tests\Unit\AutomationMarket;

use App\Services\AutomationMarket\MarketTextScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarketTextScannerTest extends TestCase
{
    /** The same list is in the CMS repository: both sides must give the same answer. */
    public function test_the_cases_shared_with_the_cms(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/automation-market-text-cases.json'), true, 4, JSON_THROW_ON_ERROR);
        $wrong = [];
        foreach ($cases['allowed'] as $text) {
            if (($found = (new MarketTextScanner)->scan($text)) !== []) {
                $wrong[] = 'should pass: '.$text.' ('.implode(', ', $found).')';
            }
        }
        foreach ($cases['refused'] as $text) {
            if ((new MarketTextScanner)->scan($text) === []) {
                $wrong[] = 'should be refused: '.$text;
            }
        }

        $this->assertSame([], $wrong);
    }

    #[DataProvider('ordinaryTexts')]
    public function test_ordinary_texts_pass(string $text): void
    {
        $this->assertSame([], (new MarketTextScanner)->scan($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryTexts(): iterable
    {
        $texts = [
            '%30 indirim', 'En az %30 indirim', '%40 indirim var', '%40indirim', '1.250,00 TL', '₺1.250.000,50', '09:00', 'Her ayın 1\'i 10:00',
            'Sipariş no: {{ trigger.order_no }}', '{{ item.email }}', '{{trigger.product_name}} şimdi %{{ trigger.discount_percent }} indirimde',
            "Merhaba {{ trigger.customer_name }},\n\nSepetinizdeki ürün indirimde.\n{{ trigger.product_url }}\n\nİyi günler.",
            '0 10 1 * *', '12.12.2026', '2026-12-12 10:00', '09:00-18:00 arası', 'stok < 5 ise', 'fiyat > 100 ve stok < 10', 'a < b ve c > d',
            'Bitti.Ve sonra devam eder', 'Stok bitti. Tekrar sipariş verin.', 'T.C. Kimlik istemez', 'Dr.Ali', 'vb. işler', 'Örn. yeni sipariş',
            'Sip.No alanı', 'sürüm 2.1.0', '3.5 kg', '500, 250, 100, 50 adetlik kademeler', '0, 250, 500, 1000, 2500', '10.000 adet', 'Barkod 8690000',
            'Yılbaşı 🎉 indirimi', 'Teşekkürler ❤️', 'İptal edilen siparişe etiket ekle', 'duplicate_and_send', 'siparis_onaylandi', 'IBAN ile ödeme', 'https yok',
            'catalog_product_price_changed', 'Yöneticiye e-posta gönderir', 'A/B testi', 'KDV (%20) dahil', '7/24 çalışır', 'saat 10:00, 12:00, 14:00',
            'Kampanya: yaz2026indirimi', 'TR pazarı için 2026 planı', 'En çok 500 kayıt', '1 ile 28 arası', 'Evet/Hayır', 'İşlem tamam… sırada ne var?',
            'Cumhuriyet Bayramı’na özel “%29” indirim', 'uzunuzunuzunuzunbirkelimeornegi', '5 gün sonra hatırlat', 'Fatura no 20261212001',
        ];
        foreach ($texts as $text) {
            yield $text => [$text];
        }
    }

    #[DataProvider('refusedTexts')]
    public function test_contact_details_secrets_and_markup_are_found(string $text, string $problem): void
    {
        $this->assertContains($problem, (new MarketTextScanner)->scan($text), json_encode((new MarketTextScanner)->scan($text)) ?: '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTexts(): iterable
    {
        $groups = [
            MarketTextScanner::EMAIL => [
                'ali@ornek.com', 'bize @ornek yazın', '@', 'ali＠ornek', 'ali﹫ornek', 'ali&#64;ornek', 'ali&commat;ornek', 'ali&amp;#64;ornek', 'ali@ornek', 'ali\x40ornek',
                'ali%40ornek', 'ali%2540ornek', 'ali (at) ornek.com', 'ali [at] ornek', 'x@{{ trigger.y }}', '{{ trigger.a }}@{{ trigger.b }}', "ali\u{200B}@\u{200B}ornek", 'aliⓐornek',
            ],
            MarketTextScanner::URL => [
                'https://ornek.com', 'HTTP://ORNEK', 'ornek.com', 'ORNEK.COM', 'www.ornek', 'ornek.com.tr', 'sub.ornek.co', 'örnek.com', 'çiçekçi.com.tr', 'ornek。com', 'ornek．com', 'ornek․com',
                'ornek[.]com', 'ornek(.)com', 'ornek (nokta) com', 'ornek nokta com', 'ornek dot com', 'ornek . com', 'ornek .com', "ornek.\u{200B}com", "orn\u{00AD}ek.com", 'оrnek.соm', 'ornek.ｃｏｍ',
                'ornek%2Ecom', 'ornek%252Ecom', 'ornek&#46;com', 'ornek&period;com', 'hxxp://ornek', 'ftp://ornek', 'javascript:alert(1)', 'mailto:ali', 'wa.me/90532', 't.me/ornek', 'bit.ly/abc',
                '//ornek/x', 'ornek.{{ trigger.x }}com', '{{ trigger.x }}.com', 'or{{ trigger.x }}nek.com', 'xn--rnek-5qa.com', 'ornek.xn--p1ai', 'пример.рф', '185.12.45.7', 'ornek.shop', 'ornek.ve', 'ORNEK.VE', 'ornek.in/x', '163.com', 'x.com', 'ornek.ist',
                'http&#58;&#47;&#47;ornek', 'ｈｔｔｐｓ：／／ornek', 'ornek.COM/ürün?x=1', 'ornek\\.com', 'https:/ornek',
            ],
            MarketTextScanner::PHONE => [
                '05321234567', '0532 123 45 67', '0 532 123 45 67', '(0532) 123 45 67', '0(532)1234567', '+905321234567', '+90 532 123 45 67', '00905321234567', '0090 532 123 45 67', '5321234567', '532 123 45 67', '532.123.45.67',
                '0 5 3 2 1 2 3 4 5 6 7', '0-5-3-2-1-2-3-4-5-6-7', '0212 555 12 34', '(212) 555 12 34', '212 555 12 34', '444 0 123', '444 01 23', '+49 30 1234567', '0049 30 1234567', '٠٥٣٢١٢٣٤٥٦٧', '０５３２１２３４５６７', "0532\u{200B}1234567",
                '0532{{ trigger.x }}1234567', '0532 {{ trigger.x }} 123 45 67', '{{ trigger.05321234567 }}', 'Tel:05321234567', '0532*123*45*67', '0532|123|45|67', '0532—123—45—67', '𝟎𝟓𝟑𝟐𝟏𝟐𝟑𝟒𝟓𝟔𝟕', '0️5️3️2️1234567',
            ],
            MarketTextScanner::IBAN => [
                'TR330006100519786457841326', 'TR33 0006 1005 1978 6457 8413 26', 'tr33 0006 1005 1978 6457 8413 26', 'DE89370400440532013000', 'DE89 3704 0044 0532 0130 00', 'GB29NWBK60161331926819', 'TR33-0006-1005-1978-6457-8413-26',
            ],
            MarketTextScanner::SECRET => [
                'sk_live_abcDEF123', 'ghp_16C7e42F292c6912E7710c838347Ae178B4a', 'AKIAIOSFODNN7EXAMPLE', 'eyJhbGciOiJIUzI1NiIsInR5cCI6', '550e8400-e29b-41d4-a716-446655440000', 'd41d8cd98f00b204e9800998ecf8427e',
                '01J8Z3K5M7N9P1Q3R5S7T9V1W3', '4111111111111111', 'Bearer abcdefghijklmnop', 'a1B2c3D4e5F6g7H8', '-----BEGIN PRIVATE KEY-----',
            ],
            MarketTextScanner::HTML => [
                '<b>kalın</b>', '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '&lt;script&gt;', '<a href=x', '<!-- x -->', '%3Cscript%3E', '<script>', '<svg/onload=x>', '＜script＞', '<SCRIPT', '</p>',
            ],
            MarketTextScanner::INVISIBLE => [
                "gizli\u{200B}metin", "sag\u{202E}sol", "x\u{2066}y", "\u{FEFF}x", "yumuşak\u{00AD}tire", "a\u{2060}b", "bos\u{3164}", "bos\u{2800}", "a\u{0000}b", "a\u{0007}b", "etiket\u{E0041}", "a\u{FE0E}b", 'gizli&#8203;metin', 'a‮b', "özel\u{E000}", "satır\u{2028}x", "a\u{200D}b",
            ],
            MarketTextScanner::EXPRESSION => [
                '{{ trigger.x | raw }}', '{{ trigger.x() }}', '{{ config.app.key }}', '{{ "a" }}', '{{ }}', '{!! x !!}', '{% if %}', '${x}', '{{ trigger..x }}', '{{ trigger.x', 'x }}', '{{ env }}', '{ { x',
            ],
            MarketTextScanner::UNREADABLE => ["bozuk\xC3"],
        ];
        foreach ($groups as $problem => $texts) {
            foreach ($texts as $index => $text) {
                yield $problem.' '.$index => [$text, $problem];
            }
        }
    }

    public function test_a_long_text_is_still_checked(): void
    {
        $text = str_repeat('Sipariş gelince müşteriye teşekkür eder ve stoğu kontrol eder. ', 900);

        $start = microtime(true);
        $this->assertSame([], (new MarketTextScanner)->scan($text));
        $this->assertContains(MarketTextScanner::URL, (new MarketTextScanner)->scan($text.'ornek.com'));
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function test_hostile_input_does_not_hang_or_slip_through(): void
    {
        foreach (['a.', '0 ', '<a ', '{{', 'a-', '(', '&amp;', '%25', '1-'] as $piece) {
            $start = microtime(true);
            (new MarketTextScanner)->scan(str_repeat($piece, 20000));
            $this->assertLessThan(5, microtime(true) - $start, $piece);
        }
    }

    public function test_identifiers_may_contain_dots_but_not_numbers_or_addresses(): void
    {
        $scanner = new MarketTextScanner;
        foreach (['scraping.run', 'trigger.name', 'trigger.id', 'core.log', 'newsletter.campaign_sent', 'n_12'] as $ok) {
            $this->assertSame([], $scanner->scanIdentifier($ok), $ok);
        }
        foreach (['ornek.com', 'www.ornek', 'trigger.ornek.com', 'x_05321234567', 'trigger.532_123_45_67'] as $bad) {
            $this->assertNotSame([], $scanner->scanIdentifier($bad), $bad);
        }
    }

    public function test_the_skeleton_folds_look_alike_letters(): void
    {
        $this->assertSame('deamon', MarketTextScanner::skeleton('Dеаmоn'));
        $this->assertSame('codron', MarketTextScanner::skeleton(' Çôd-Ron '));
    }
}
