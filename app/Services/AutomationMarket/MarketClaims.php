<?php

namespace App\Services\AutomationMarket;

/**
 * Finds claims of trust a customer may not make: our name, "approved by Deamon", a bare
 * "Onaylı" and badge-like signs. The only badge is the one Plane gives. Pure.
 */
final class MarketClaims
{
    private const OURS = ['deamon', 'codron'];

    /** Real names one letter away from ours. */
    private const REAL_NAMES = ['damon', 'demon', 'eamon', 'deacon', 'codon', 'condron'];

    /** Ticks, shields, medals. */
    private const SIGNS = '/[\x{2705}\x{2713}\x{2714}\x{2611}\x{221A}\x{237B}\x{272A}\x{1F5F8}\x{1F5F9}\x{1F6E1}\x{1F530}\x{1F396}\x{1F3C5}\x{1F197}\x{1F50F}\x{1F510}]/u';

    private const ADJECTIVES = 'onayli|onaylanmis|dogrulanmis|resmi|verified|official|approved|certified|sertifikali';

    /** Also as a sentence of their own: "Onaylandı." */
    private const STATEMENTS = self::ADJECTIVES.'|onaylandi|dogrulandi|onaylidir|onaylanmistir|dogrulanmistir|resmidir';

    /** "Onaylı otomasyon" praises the flow, "onaylı sipariş" is a kind of order. */
    private const FLOWS = '(?:otomasyon|sablon|akis|surum|yayinci|eklenti|automation|template|workflow|publisher|version)';

    /** Next to our name; not "onaylanınca", which tells when the flow runs. */
    private const APPROVAL = self::STATEMENTS.'|onayladi|onayindan|onayiyla|onayi|dogruladi|onerilen|onerisi|onerir|onerdi|tavsiyesi|tavsiye|guvenceli|guvencesi|guvencesiyle|garantili|garantisi|guvenli|guvenilir|imzali|tarafindan|ekibi|ekibinin|ekibinden|recommended|trusted|secure|team|partner|ortagi';

    /** A publisher name of a site that is not ours. */
    public static function isForbiddenPublisher(string $publisher): bool
    {
        $words = self::words($publisher);
        if (self::namesUs($words) || preg_match(self::SIGNS, $publisher) === 1) {
            return true;
        }
        foreach ($words as $word) {
            // "Resmiye" is a first name, so the short word must stand alone.
            if (preg_match('/^(?:'.self::STATEMENTS.')$|onayli|dogrulanmis|verified|official/', $word) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What is wrong with a name or a summary, in Turkish; null when nothing is.
     */
    public static function problem(string $text): ?string
    {
        if (preg_match(self::SIGNS, $text) === 1) {
            return 'onay rozeti gibi görünen işaretler kullanılamaz';
        }
        if (self::claimsOurApproval($text)) {
            return 'Deamon ya da CodRon onayı varmış gibi yazılamaz';
        }

        // Parts between punctuation: "Fiyat takibi (Onaylı)", "Resmî: sipariş akışı".
        foreach (preg_split('/[.,:;!?()\[\]{}|\/"“”«»•·*~\n]+|\s[-–—]\s/u', $text) ?: [] as $part) {
            $part = implode(' ', self::words($part, pairs: false));
            if (preg_match('/^(?:(?:yuzde|100|tamamen|ve|and|cok) )*(?:'.self::STATEMENTS.')(?: (?:ve|and|'.self::STATEMENTS.'))*$/', $part) === 1
                || preg_match('/(?:^| )(?:'.self::ADJECTIVES.')$/', $part) === 1
                || preg_match('/(?:^| )(?:'.self::ADJECTIVES.') (?:bir )?'.self::FLOWS.'/', $part) === 1
                || preg_match('/(?:^| )(?:resmi|official|verified) (?:\w+ ){1,2}'.self::FLOWS.'/', $part) === 1) {
                return 'onaylı, doğrulanmış ya da resmî olduğu yazılamaz; rozeti Plane verir';
            }
        }

        return null;
    }

    /** "Deamon onaylı", "CodRon ekibi tarafından doğrulandı"; "Deamon paneline yazar" is fine. */
    public static function claimsOurApproval(string $text): bool
    {
        $words = self::words($text);

        return self::namesUs($words) && preg_grep('/^(?:'.self::APPROVAL.')$/', $words) !== [];
    }

    /**
     * @param  list<string>  $words
     */
    private static function namesUs(array $words): bool
    {
        foreach ($words as $index => $word) {
            // Letters that look like others side by side: "Dearnon", "cleamon".
            foreach (array_unique([$word, strtr($word, ['rn' => 'm']), strtr($word, ['cl' => 'd']), strtr($word, ['rn' => 'm', 'cl' => 'd'])]) as $form) {
                foreach (self::OURS as $ours) {
                    $near = strlen($form) >= 5 && strlen($form) <= 7 && ! in_array($form, self::REAL_NAMES, true) && levenshtein($form, $ours) <= 1;
                    if (str_contains($form, $ours) || $near) {
                        return true;
                    }
                }
                if (str_contains($form, 'daemon')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Words as ASCII letters, digits read as the letters they look like. With $pairs also what
     * words written apart give together when that is one of the words looked for: "Dea mon", "O n a y l ı".
     *
     * @return list<string>
     */
    private static function words(string $text, bool $pairs = true): array
    {
        // "Deamon'un" is our name with a suffix; "DeamonResmi" stays one word.
        $words = [];
        foreach (preg_split('/[^\p{L}\p{M}\p{N}@$€!|]+/u', $text) ?: [] as $word) {
            $plain = MarketTextScanner::skeleton($word);
            $words[] = preg_match('/[a-z]/', $plain) === 1
                ? strtr($plain, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b'])
                : $plain;
        }
        $words = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));
        if (! $pairs) {
            return $words;
        }

        $joined = [];
        $count = count($words);
        for ($from = 0; $from < $count; $from++) {
            $together = $words[$from];
            for ($to = $from + 1; $to < $count && strlen($together) < 14; $to++) {
                $together .= $words[$to];
                if (in_array(strtr($together, ['rn' => 'm']), self::OURS, true) || preg_match('/^(?:'.self::STATEMENTS.')$/', $together) === 1) {
                    $joined[] = strtr($together, ['rn' => 'm']);
                }
            }
        }

        return [...$words, ...$joined];
    }
}
