<?php

namespace App\Services\SiteAssistant\Worker;

/**
 * Takes card and Turkish identity numbers out of what a customer wrote before it leaves Plane. Only for the
 * tools that show requests (TOOLS): site content is edited by the model, and a masked value could be written back.
 */
final class PersonalNumbers
{
    /** Tools whose answers hold words of the customer: this request with all its messages, and earlier ones. */
    public const TOOLS = ['get_change_request', 'list_past_requests'];

    private const CARD = '[kart numarası gizlendi]';

    /** Between two groups of digits: blank, dot, hyphen, new line; also as they are written inside JSON. */
    private const GAP = '(?:[ \t\r\n.\-]|\xC2\xA0|\\\\[nrt]|\\\\u00[aA]0)';

    public static function hide(string $text): string
    {
        $text = (string) preg_replace_callback('/(TR\s?)?(\d++(?:'.self::GAP.'{1,4}+\d++)++|(?<!\d)\d{15,16}+(?!\d))/i', static fn (array $match): string => $match[1].self::hideCards($match[2], $match[1] !== ''), $text);

        return (string) preg_replace_callback('/(?<!\d)[1-9]\d{10}(?!\d)/', static fn (array $match): string => self::isIdentity($match[0]) ? '[kimlik numarası gizlendi]' : $match[0], $text);
    }

    /** A card number begins and ends with a group; other numbers may stand right before or after it. */
    private static function hideCards(string $run, bool $afterCountry): string
    {
        // Odd entries are the gaps.
        $parts = preg_split('/('.self::GAP.'+)/', $run, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$run];
        $count = count($parts);
        $from = $afterCountry ? self::afterIban($parts) : 0;
        $hidden = implode('', array_slice($parts, 0, $from));
        for ($start = $from; $start < $count; $start += 2) {
            $end = self::cardEnd($parts, $start);
            $hidden .= $end === null ? $parts[$start] : self::CARD;
            $start = $end ?? $start;
            $hidden .= $parts[$start + 1] ?? '';
        }

        return $hidden;
    }

    /** @param  list<string>  $parts */
    private static function cardEnd(array $parts, int $start): ?int
    {
        $digits = '';
        $tight = true;
        $long = true;
        for ($end = $start; isset($parts[$end]) && strlen($digits) < 16; $end += 2) {
            $tight = $tight && ($end === $start || in_array($parts[$end - 1], [' ', '-'], true));
            $long = $long && strlen($parts[$end]) >= 4;
            $digits .= $parts[$end];
            // Small groups with dots or new lines between them are prices, dates and phone numbers.
            if (in_array(strlen($digits), [15, 16], true) && ($tight || $long) && self::isCard($digits)) {
                return $end;
            }
        }

        return null;
    }

    /**
     * An account number the customer wants on the site stays readable: 24 digits after "TR".
     *
     * @param  list<string>  $parts
     */
    private static function afterIban(array $parts): int
    {
        $digits = 0;
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0 && ($digits += strlen($part)) >= 24) {
                return $digits === 24 ? $index + 2 : 0;
            }
        }

        return 0;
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
