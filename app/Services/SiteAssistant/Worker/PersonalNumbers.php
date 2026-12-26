<?php

namespace App\Services\SiteAssistant\Worker;

/**
 * Takes card and Turkish identity numbers out of what a customer wrote before it leaves Plane. Only for the
 * request text: site content is edited by the model, and a masked value could be written back.
 */
final class PersonalNumbers
{
    public static function hide(string $text): string
    {
        $text = (string) preg_replace_callback('/(?<![\d.,])\d(?:[ -]?\d){14,15}(?![\d])/', static fn (array $match): string => self::isCard((string) preg_replace('/\D/', '', $match[0])) ? '[kart numarası gizlendi]' : $match[0], $text);

        return (string) preg_replace_callback('/(?<!\d)[1-9]\d{10}(?!\d)/', static fn (array $match): string => self::isIdentity($match[0]) ? '[kimlik numarası gizlendi]' : $match[0], $text);
    }

    private static function isCard(string $digits): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $index => $digit) {
            $value = (int) $digit * ($index % 2 === 1 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return in_array($digits[0], ['2', '3', '4', '5', '6', '9'], true) && $sum % 10 === 0;
    }

    private static function isIdentity(string $digits): bool
    {
        $d = array_map(intval(...), str_split($digits));
        $odd = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $even = $d[1] + $d[3] + $d[5] + $d[7];

        return (($odd * 7 - $even) % 10 + 10) % 10 === $d[9] && array_sum(array_slice($d, 0, 10)) % 10 === $d[10];
    }
}
