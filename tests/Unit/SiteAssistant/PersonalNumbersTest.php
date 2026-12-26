<?php

namespace Tests\Unit\SiteAssistant;

use App\Services\SiteAssistant\Worker\PersonalNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersonalNumbersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function cards(): iterable
    {
        yield 'dots' => ['4111.1111.1111.1111'];
        yield 'lines' => ["4111\n1111\r\n1111\n1111"];
        yield 'two lines' => ["4111 1111\n1111 1111"];
        yield 'lines inside JSON' => ['4111\n1111\r\n1111\n1111'];
        yield 'hard blanks' => ["4111\u{00A0}1111\u{00A0}1111\u{00A0}1111"];
        yield 'hyphens with blanks' => ['4111 - 1111 - 1111 - 1111'];
        yield 'single digits' => ['4 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1'];
        yield 'fifteen digits' => ['3782.822463.10005'];
        yield 'whole' => ['4111111111111111'];
    }

    #[DataProvider('cards')]
    public function test_a_card_number_is_hidden_however_it_is_split(string $card): void
    {
        $this->assertSame('Kart [kart numarası gizlendi] bitti', PersonalNumbers::hide('Kart '.$card.' bitti'));
        // Other numbers right next to it do not shield it.
        $this->assertSame('No 0 [kart numarası gizlendi] 12 28', PersonalNumbers::hide('No 0 '.$card.' 12 28'));
    }

    public function test_other_numbers_stay(): void
    {
        foreach ([
            "0532 111 22 33\n0533 111 22 33\n0534 111 22 33",
            '4.250 5.000 3.200 1.800 2.750 4.900',
            '26.12.2026 14.00-18.00, 27.12.2026 09.00-13.00',
            'TR33 0006 1005 1978 6457 8413 26',
            'TR41 1111 1111 1111 1110 0000 00',
            'TR330006100519786457841326',
            '86900000000014111111111111111',
            '4111 1111 1111 1112',
        ] as $text) {
            $this->assertSame($text, PersonalNumbers::hide($text));
        }
    }
}
