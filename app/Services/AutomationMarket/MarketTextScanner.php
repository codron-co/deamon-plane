<?php

namespace App\Services\AutomationMarket;

use Normalizer;
use UnexpectedValueException;

/**
 * Finds contact details, addresses, secrets and markup in one piece of market text.
 *
 * Pure: no database, no config. A text is read in several forms, because the same
 * address can be written with look-alike letters, HTML entities, percent codes or
 * with an empty variable in the middle. A hit in any form counts.
 */
final class MarketTextScanner
{
    public const EMAIL = 'email';

    public const URL = 'url';

    public const PHONE = 'phone';

    public const IBAN = 'iban';

    public const SECRET = 'secret';

    public const HTML = 'html';

    public const INVISIBLE = 'invisible';

    public const EXPRESSION = 'expression';

    /** Not valid text, or the checks could not read it: refused, never waved through. */
    public const UNREADABLE = 'unreadable';

    /** The CMS resolver's grammar (TemplateResolver::PATTERN) and roots. */
    private const EXPRESSION_PATTERN = '/\{\{\s*((?:trigger|steps|item|now|loop)(?:\.[A-Za-z0-9_]{1,64}){0,10})\s*\}\}/';

    /** Between two digits of a phone number people write spaces, dots, dashes, brackets. */
    private const SEP = '[\s.\-()\/_*|;~\']{0,3}';

    /** The same with a comma and a colon: only right after a full area code. */
    private const WIDE_SEP = '[\s.,:\-()\/_*|;~\']{0,3}';

    /**
     * Area codes in use: landlines, service numbers and every mobile prefix except 500, so that
     * "0 250 500 1000" and "320 180 75 20" stay numbers.
     */
    private const AREA = '(?:2(?:1[26]|2[2468]|3[26]|4[268]|5[268]|6[246]|7[246]|8[2468])|3(?:1[28]|2[2468]|3[28]|4[2468]|5[2468]|6[2468]|7[02468]|8[02468]|92)'
        .'|4(?:1[246]|2[2468]|3[2468]|4[26]|5[2468]|6[246]|7[2468]|8[2468])|5(?!00)\d\d|8(?:00|11|22|50|88))';

    /** Endings that count after any name, "x.com" and "163.com" included. */
    private const MAIN_TLDS = ['com', 'net', 'org', 'tr', 'co', 'io'];

    /** Common enough to count when the dot is written out or stands apart: "ornek nokta net". */
    private const SPOKEN_TLDS = ['com', 'net', 'org', 'tr', 'co', 'io', 'info', 'biz', 'shop', 'store', 'online', 'site', 'xyz'];

    /**
     * Endings that are also words a Turkish sentence starts with. "Bitti.Ve sonra" and "Fiyat.Net tutar"
     * miss a space; "ornek.ve", "ORNEK.VE" and "Ornek.Net/x" are addresses.
     */
    private const SENTENCE_WORDS = [
        'net', 'info', 'top', 'no', 'istanbul', 'kim', 'tel', 'bar', 'art', 'pay', 'moda', 'film',
        'ad', 'al', 'an', 'as', 'at', 'az', 'be', 'et', 'in', 'is', 'it', 'ki', 'la', 'mu', 'na', 'ne', 'so', 'su', 've', 'ye',
    ];

    /** "KDV.li", "SGK.ye": a suffix after a short name in capitals. */
    private const SUFFIXES = ['in', 'la', 'li', 'mu', 'na', 'ne', 'si', 'su', 'ye'];

    /** Shortened words that stand before these endings: "sip.no", "San.ve Tic.Ltd.". */
    private const ABBREVIATIONS = [
        'sip', 'sipariş', 'siparis', 'fat', 'fatura', 'sıra', 'sira', 'seri', 'takip', 'ürün', 'urun', 'müş', 'mus', 'ref', 'kart', 'tel',
        'san', 'tic', 'paz', 'ith', 'ihr', 'inş', 'ins', 'tur', 'taş', 'tas', 'gıd', 'gid', 'teks', 'oto', 'mad', 'müh', 'muh',
    ];

    private const ABBREVIATED_ENDINGS = ['no', 've', 'ltd', 'as'];

    /** Look-alike letters of other alphabets and the Turkish letters people swap for ASCII. */
    private const LOOKALIKES = [
        'а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'е' => 'e', 'ё' => 'e', 'һ' => 'h', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'к' => 'k',
        'ӏ' => 'l', 'м' => 'm', 'н' => 'h', 'п' => 'n', 'о' => 'o', 'р' => 'p', 'ԛ' => 'q', 'г' => 'r', 'ѕ' => 's', 'т' => 't', 'ц' => 'u',
        'ѵ' => 'v', 'ԝ' => 'w', 'х' => 'x', 'у' => 'y', 'А' => 'a', 'В' => 'b', 'С' => 'c', 'Е' => 'e', 'Ё' => 'e', 'Н' => 'h', 'І' => 'i',
        'Ј' => 'j', 'К' => 'k', 'М' => 'm', 'О' => 'o', 'Р' => 'p', 'Ѕ' => 's', 'Т' => 't', 'Х' => 'x', 'У' => 'y',
        'α' => 'a', 'β' => 'b', 'ϲ' => 'c', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'μ' => 'm', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p',
        'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ω' => 'w', 'Α' => 'a', 'Β' => 'b', 'Ε' => 'e', 'Ζ' => 'z', 'Η' => 'h', 'Ι' => 'i', 'Κ' => 'k',
        'Μ' => 'm', 'Ν' => 'n', 'Ο' => 'o', 'Ρ' => 'p', 'Τ' => 't', 'Υ' => 'y', 'Χ' => 'x', 'օ' => 'o', 'ո' => 'n', 'ս' => 'u', 'հ' => 'h',
        'ı' => 'i', 'İ' => 'I', 'ɑ' => 'a', 'ɡ' => 'g', 'ɩ' => 'i', 'ʟ' => 'l', 'ᴄ' => 'c', 'ᴏ' => 'o', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴛ' => 't', 'ʀ' => 'r',
    ];

    /** Characters that look like a dot, a slash, a colon or an at sign. */
    private const PUNCTUATION = [
        '。' => '.', '｡' => '.', '．' => '.', '․' => '.', '·' => '.', '•' => '.', '∙' => '.', '⋅' => '.', '・' => '.', 'ꓸ' => '.', '۔' => '.', '܁' => '.', '᛫' => '.', '‧' => '.', '٠' => '0',
        '⁄' => '/', '∕' => '/', '⧸' => '/', '╱' => '/', '։' => ':', '∶' => ':', 'ː' => ':', '꞉' => ':', 'ꓽ' => ':',
        '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '−' => '-',
        'ⓐ' => '@', '⒜' => '@', '🅐' => '@', '🄰' => '@',
    ];

    /** First digit of every decimal digit block that compatibility normalisation leaves alone. */
    private const DIGIT_ZEROS = [
        0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0DE6, 0x0E50, 0x0ED0,
        0x0F20, 0x1040, 0x1090, 0x17E0, 0x1810, 0x1946, 0x19D0, 0x1A80, 0x1A90, 0x1B50, 0x1BB0, 0x1C40, 0x1C50, 0xA620, 0xA8D0,
        0xA900, 0xA9D0, 0xA9F0, 0xAA50, 0xABF0,
    ];

    /**
     * @return list<string> problem codes (constants above), each once
     */
    public function scan(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            return [self::UNREADABLE];
        }

        try {
            return $this->scanReadable($text);
        } catch (UnexpectedValueException) {
            return [self::UNREADABLE];
        }
    }

    /**
     * @return list<string>
     */
    private function scanReadable(string $text): array
    {
        $found = [];
        if ($this->hasInvisible($text)) {
            $found[self::INVISIBLE] = true;
        }

        $clean = $this->readable($text);

        // An entity can hide the braces of a variable or an invisible character too.
        if ($clean !== $text && $this->hasInvisible($this->decodeEscapes($text))) {
            $found[self::INVISIBLE] = true;
        }

        $outside = self::sub(self::EXPRESSION_PATTERN, ' ', $clean);
        if (self::hit('/\{\s*\{|\}\s*\}|\{%|%\}|\$\{|<\?|\{!!/u', $outside)) {
            $found[self::EXPRESSION] = true;
        }

        // Without variables there may be no @ at all: `x@{{ trigger.y }}` builds an address at run time.
        if (str_contains($outside, '@')) {
            $found[self::EMAIL] = true;
        }

        // An address finished by a variable: `ornek.{{ trigger.x }}`. Dates and counters are numbers.
        $counted = self::sub('/\{\{\s*(?:now|loop)\.[A-Za-z0-9_.]+\s*\}\}/', '1', $clean);
        if (self::hit('/(?:\p{L}[\p{N}_\-]*|\}\})\.\{\{/u', $counted)
            || $this->hasDomain(self::sub(self::EXPRESSION_PATTERN, '.', $counted))) {
            $found[self::URL] = true;
        }

        // Letters written one by one: "o r n e k . c o m".
        $joined = $this->joinLetters($clean);
        if ($joined !== $clean && $this->hasUrl($this->joinDots($joined))) {
            $found[self::URL] = true;
        }

        // A variable path can carry digits too: {{ trigger.05321234567 }}.
        foreach (self::expressions($clean) as $path) {
            foreach ($this->scanIdentifier($path) as $problem) {
                $found[$problem] = true;
            }
        }

        foreach ($this->forms($clean) as $form) {
            foreach ($this->problems($form) as $problem) {
                $found[$problem] = true;
            }
        }

        // Percent codes: "%40 indirim" is a discount, "ali%40ornek" is an address. Only an @ between two names counts here.
        $decoded = $this->percentDecoded($clean);
        if ($decoded !== $clean) {
            if ($this->hasInvisible($decoded)) {
                $found[self::INVISIBLE] = true;
            }
            foreach ($this->forms($this->readable($decoded)) as $form) {
                foreach ($this->problems($form) as $problem) {
                    $found[$problem] = true;
                }
                if (self::hit('/[\p{L}\p{N}_.+\-]@[\p{L}\p{N}]/u', $form)) {
                    $found[self::EMAIL] = true;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * For identifiers that are not prose (node ids, step keys, variable paths): dots are part of
     * their form, so only an address with a main ending, a number or a secret counts.
     *
     * @return list<string>
     */
    public function scanIdentifier(string $text): array
    {
        $plain = strtr($text, ['.' => ' ', '_' => ' ']);
        $found = [];
        if (self::hit('~(?:^|\.)www\.|\.(?:com|net|org)(?:\.|$)|^https?\b~i', $text)) {
            $found[] = self::URL;
        }
        if ($this->hasPhone($plain)) {
            $found[] = self::PHONE;
        }
        if ($this->hasIban($plain)) {
            $found[] = self::IBAN;
        }
        if ($this->hasSecret($plain)) {
            $found[] = self::SECRET;
        }

        return $found;
    }

    /**
     * Variable paths used in a text, e.g. `trigger.order_no`.
     *
     * @return list<string>
     */
    public static function expressions(string $text): array
    {
        preg_match_all(self::EXPRESSION_PATTERN, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** The text somebody wrote around the variables. */
    public static function withoutExpressions(string $text): string
    {
        return trim((string) preg_replace(self::EXPRESSION_PATTERN, '', $text));
    }

    /**
     * Lower-case ASCII skeleton: look-alike letters, accents and digits folded, the rest dropped.
     */
    public static function skeleton(string $text): string
    {
        $text = (string) Normalizer::normalize($text, Normalizer::FORM_KC);
        $text = strtr($text, self::LOOKALIKES);
        $text = self::sub('/\p{M}+/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_D));

        return self::sub('/[^a-z0-9]+/', '', strtolower(strtr($text, ['ø' => 'o', 'Ø' => 'o', 'đ' => 'd', 'Đ' => 'd', 'ð' => 'd', '@' => 'a', '$' => 's', '€' => 'e', '|' => 'l', '!' => 'i'])));
    }

    /**
     * The same text as a reader could put it together: variables removed (joins what they
     * split), replaced by a word (an address built from a variable), and with look-alike
     * letters folded.
     *
     * @return list<string>
     */
    private function forms(string $text): array
    {
        $forms = [];
        foreach ([' ', '', 'x'] as $replacement) {
            $plain = self::sub(self::EXPRESSION_PATTERN, $replacement, $text);
            $forms[] = $plain;
            $forms[] = $this->joinDots(strtr($plain, self::LOOKALIKES));
        }

        return array_values(array_unique($forms));
    }

    /**
     * @return list<string>
     */
    private function problems(string $text): array
    {
        $found = [];
        if ($this->hasUrl($text)) {
            $found[] = self::URL;
        }
        if ($this->hasPhone($text)) {
            $found[] = self::PHONE;
        }
        if ($this->hasIban($text)) {
            $found[] = self::IBAN;
        }
        if ($this->hasSecret($text)) {
            $found[] = self::SECRET;
        }
        if ($this->hasHtml($text)) {
            $found[] = self::HTML;
        }

        return $found;
    }

    private function hasUrl(string $text): bool
    {
        return self::hit('~\bhttps?\s*:|[a-z][a-z0-9+.\-]*\s*:\s*[/\\\\]\s*[/\\\\]|(?<![:/])//[\p{L}\p{N}]|(?<![\p{L}\p{N}])www(?:\s*\.|\s+[\p{L}\p{N}\-]+\s+(?:com|net|org|info|biz|app|xyz|site|online|store|shop)(?![\p{L}\p{N}]))|\b(?:javascript|vbscript|mailto)\s*:|\bdata:[a-z]+/~iu', $text)
            // "t.me", "t me/ornek", "bit ly/abc"
            || self::hit('~\b(?:wa|t)\.me\b|(?<![\p{L}\p{N}])(?:wa|t)[\s.,]{1,3}me\s*/|[\p{L}\p{N}]\s+(?:com|org|ly|me|gg|co|xyz|io)\s*/\s*[\p{L}\p{N}]~iu', $text)
            // "ornek com", "ornek-com"
            || self::hit('~[\p{L}\p{N}][\s\-_/]{1,3}com(?![\p{L}\p{N}])~iu', $text)
            || $this->hasDomain($text)
            || $this->hasIpAddress($text);
    }

    /** "name.ending" where the ending is a top-level domain and the pair is not two Turkish words. */
    private function hasDomain(string $text): bool
    {
        // The ending is only looked at, so "www.ornek.com" is read as two pairs.
        $count = preg_match_all('~([\p{L}\p{M}\p{N}_\-]{1,63})\.(?=(xn--[a-z0-9\-]+|[\p{L}\p{M}]+)(:\d|.)?)~iu', $text, $pairs, PREG_SET_ORDER);
        if ($count === false) {
            throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());
        }
        foreach ($pairs as $pair) {
            if ($this->isDomain($pair[1], $pair[2], $pair[3] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function isDomain(string $name, string $ending, string $next): bool
    {
        $tld = self::lower($ending);
        if (! MarketTlds::has($tld) || (self::hit('/^\p{N}/u', $next) && ! in_array($tld, ['com', 'net', 'org'], true))) {
            return false;
        }

        $sentenceWord = in_array($tld, self::SENTENCE_WORDS, true);
        if (! self::hit('~^(?:[/\\\\#]|:\d)~', $next)) {
            $capitalised = self::hit('/^\p{Lu}\p{Ll}+$/u', $ending);
            if (($sentenceWord && $capitalised) || $ending === 'TL'
                || (in_array($tld, self::ABBREVIATED_ENDINGS, true) && in_array(self::lower($name), self::ABBREVIATIONS, true))
                || (in_array($ending, self::SUFFIXES, true) && self::hit('/^\p{Lu}{2,4}$/u', $name))) {
                return false;
            }
        }
        if (in_array($tld, self::MAIN_TLDS, true)) {
            return true;
        }

        // "T.C.İstanbul" and "1.si" are text, "777.bet" is not.
        $length = mb_strlen(trim($name, '_-'));

        return $length >= 2 && (self::hit('/\p{L}/u', $name) || (! $sentenceWord && strlen($tld) >= 3 && $ending === $tld));
    }

    /** A public-looking IPv4 address; "1.2.3.4" alone is a clause number. */
    private function hasIpAddress(string $text): bool
    {
        $part = '(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)';
        if (preg_match_all('/(?<![\d.])'.$part.'(?:\.'.$part.'){3}(?![\d.,]*\d)(:\d|\/)?/', $text, $matches, PREG_SET_ORDER) === false) {
            throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());
        }
        foreach ($matches as $match) {
            if (isset($match[1]) || max(array_map(intval(...), explode('.', $match[0]))) > 9) {
                return true;
            }
        }

        return false;
    }

    private function hasPhone(string $text): bool
    {
        $s = self::SEP;
        $any = self::WIDE_SEP;
        $area = self::AREA;

        $patterns = [
            // Turkish, 0 and the area code together: the rest in any grouping.
            '/(?<!\d)0'.$area.'(?:'.$any.'\d){7}(?!\d)/u',
            // 0 / 90 / +90 / 0090 apart from the area code. No comma here: "0, 250, 500, 1000" is a price list.
            '/(?<!\d)(?:\+?\s*90|00\s*90|0)'.$s.'0?'.$area.'(?:'.$s.'\d){7}(?!\d)/u',
            // The same, every digit apart.
            '/(?<!\d)(?:9[\s.,\-_]{1,3})?0[\s.,\-_]{1,3}[2-58](?:[\s.,\-_]{1,3}\d){9}(?![\s.,\-_]{0,3}\d)/u',
            // Mobile without the leading 0.
            '/(?<![\d.,])5(?!00)\d\d'.$any.'\d{3}'.$any.'\d{2}'.$any.'\d{2}(?!\d)/u',
            '/(?<![\d.,])5[0-5]\d\d[ \-.]\d\d[ \-.]\d\d[ \-.]\d\d(?![\d.,]*\d)/u',
            // Landline without the leading 0, written as a phone number; subscriber numbers start with 2 to 9.
            '/(?<![\d.,])(?:'.$area.'[ \-.][2-9]\d\d[ \-.]\d{2}[ \-.]\d{2}|\('.$area.'\)\s*\d{3}[ \-.]?\d{2}[ \-.]?\d{2})(?![\d.,]*\d)/u',
            // Short business numbers: 444 0 123, 444 01 23.
            '/(?<![\d.,])444[ \-.]\d[ \-.]?\d[ \-.]?\d[ \-.]?\d(?![\d.,]*\d)/u',
            // Any country, written with + or 00.
            '/(?<![\p{L}\p{N}.,:])(?:\+|00)\s*[1-9](?:'.$s.'\d){7,13}(?!\d)/u',
        ];

        foreach ($patterns as $pattern) {
            if (self::hit($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    private function hasIban(string $text): bool
    {
        $upper = mb_strtoupper($text);
        if (self::hit('/(?<![A-Z0-9])TR[\s.\-]{0,3}\d\d(?:[\s.\-]{0,3}\d){14,}/u', $upper)) {
            return true;
        }

        // Other countries: whole or in groups of four, and the check digits must hold.
        preg_match_all('/(?<![A-Z0-9])[A-Z]{2}\d{2}(?:[A-Z0-9]{11,30}|(?:[ \-][A-Z0-9]{4}){2,7}(?:[ \-][A-Z0-9]{1,4})?)(?![A-Z0-9])/u', $upper, $matches);
        foreach ($matches[0] as $candidate) {
            if ($this->ibanChecksum(self::sub('/[^A-Z0-9]/', '', $candidate))) {
                return true;
            }
        }

        return false;
    }

    private function ibanChecksum(string $iban): bool
    {
        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            $value = ctype_digit($char) ? $char : (string) (ord($char) - 55);
            foreach (str_split($value) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }

    private function hasSecret(string $text): bool
    {
        // Known key shapes, whatever their length.
        if (self::hit('/(?<![A-Za-z0-9])(?:sk|pk|rk)[-_](?:live|test|proj|ant)[-_][A-Za-z0-9]|(?<![A-Za-z0-9])(?:gh[pousr]_|github_pat_|glpat-|xox[abprs]-|AKIA[0-9A-Z]{8}|AIza[0-9A-Za-z_-]{10}|ya29\.|eyJ[A-Za-z0-9_-]{10}|plane_mcp_)|-----BEGIN|\bBearer\s+[A-Za-z0-9._~+\/-]{12}/', $text)) {
            return true;
        }

        preg_match_all('/[A-Za-z0-9]{16,}/', $text, $runs);
        foreach ($runs[0] as $run) {
            // "siparisguncelleme2026" changes once between letters and digits; keys, hashes and ULIDs keep changing.
            $changes = preg_match_all('/(?<=\d)[A-Za-z]|(?<=[A-Za-z])\d/', $run);
            $length = strlen($run);
            if (ctype_digit($run) || $changes >= 4 || ($length >= 24 && $changes >= 2) || ($length >= 24 && preg_match_all('/[a-z][A-Z]/', $run) >= 4)) {
                return true;
            }
        }

        // Tokens that carry separators: UUID, base64, dotted keys.
        preg_match_all('~[A-Za-z0-9+/=_\-]{32,}~', $text, $runs);
        foreach ($runs[0] as $run) {
            if (self::hit('/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-/i', $run)
                || (preg_match_all('/\d/', $run) >= 4 && self::hit('/[a-z]/', $run) && self::hit('/[A-Z]/', $run))) {
                return true;
            }
        }

        return self::hit('/[\p{L}\p{N}]{80,}/u', $text);
    }

    private function hasHtml(string $text): bool
    {
        // A short tag left open needs an attribute: "a <b olur" is a comparison.
        return self::hit('~</?[a-z][^<>]*>|</?(?:a|b|i|u|p|br|hr)(?:/|\s+[a-z:-]+\s*=)|</?(?:div|span|img|svg|math|script|style|iframe|object|embed|form|input|button|link|meta|base|video|audio|body|html|table|template|details|marquee)(?![\p{L}\p{N}])|<!--|<!\[|<!doctype|\bon(?:error|load|click|mouseover|focus)\s*=~iu', $text);
    }

    /**
     * Invisible, direction-changing, private-use and control characters. Emoji keep their
     * variation selector and joiner; a line break and a tab are fine.
     */
    private function hasInvisible(string $text): bool
    {
        $text = self::sub('/(?<=[\p{So}\p{Sk}\x{FE0F}])\x{200D}(?=\p{So})/u', '', $text);
        $text = self::sub('/(?<=[\p{So}\p{Sm}\p{Po}0-9#*])\x{FE0F}/u', '', $text);

        return self::hit('/[\p{Cf}\p{Co}\p{Cs}\x{2028}\x{2029}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FFA0}\x{FFFC}\x{FFFD}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]|(?![\n\r\t])\p{Cc}/u', $text);
    }

    /**
     * One plain form for the checks: escapes decoded, compatibility characters folded,
     * invisible characters and marks on digits removed, written-out dots and at signs turned back.
     */
    private function readable(string $text): string
    {
        $text = $this->decodeEscapes($text);
        $text = self::sub('/[\p{Cf}\p{Me}\x{034F}\x{115F}\x{1160}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]|(?![\n\r\t])\p{Cc}/u', '', $text);
        $text = strtr($text, self::PUNCTUATION);
        $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);
        $text = strtr(is_string($normalized) ? $normalized : $text, self::PUNCTUATION + self::digitMap());

        $text = self::sub('/\\\\+(?=[.@:\/])/', '', $text);

        // ornek[.]com, ornek (nokta) com, ornek nokta com, ali (at) ornek
        $text = self::sub('/\s*[\[({<]\s*(?:\.|dot|nokta)\s*[\])}>]\s*/iu', '.', $text);
        $text = self::sub('/\s*(?:\[\s*(?:@|at)\s*\]|[({<]\s*@\s*[)}>]|[({<]\s*at\s*[)}>](?=\s*[\p{L}\p{N}\-]+\s*\.))\s*/iu', '@', $text);

        return $this->joinDots($text);
    }

    /** A dot written out, set apart or swapped for a comma, when an ending follows it. */
    private function joinDots(string $text): string
    {
        // "ornek nokta com", "ornek .com", "ornek . com"
        $text = preg_replace_callback(
            '/(?<=[\p{L}\p{N}])(?:\s+(?:dot|nokta)\s+|\s+\.\s*)(?=(\p{L}+)(?!\p{L}))/iu',
            static function (array $match): string {
                $tld = self::lower($match[1]);
                $counts = in_array($tld, self::SPOKEN_TLDS, true) || (MarketTlds::has($tld) && ! in_array($tld, self::SENTENCE_WORDS, true));

                return $counts ? '.' : $match[0];
            },
            $text,
        ) ?? throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());

        // "ornek.c o m"
        $text = self::sub('/(?<=[\p{L}\p{N}])\s*[.,]\s*c[\s\-_.]+o[\s\-_.]+m(?!\p{L})/iu', '.com', $text);
        // "ornek. com", "ornek,com"; a sentence may start in lower case, so only endings that are no Turkish words.
        $text = self::sub('/(?<=[\p{L}\p{N}])\.\s+(?=(?:com|org|app|xyz|biz|finance|social)(?![\p{L}\p{N}]))/u', '.', $text);

        return self::sub('/(?<=[\p{L}\p{N}])(?:\s*[,;:|*]\s*(?=com(?!\p{L}))|,(?=(?:org|xyz|biz)(?!\p{L})))/iu', '.', $text);
    }

    /** Single letters set apart, put together: "o r n e k", "o-r-n-e-k". */
    private function joinLetters(string $text): string
    {
        return preg_replace_callback(
            '/(?<![\p{L}\p{N}])(?:[\p{L}\p{N}:\/][\s\-_*]+){2,}[\p{L}\p{N}\/](?![\p{L}\p{N}])/u',
            static fn (array $match): string => self::sub('/[\s\-_*]+/', '', $match[0]),
            $text,
        ) ?? throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());
    }

    /** HTML entities, and @ / \x40 written as text. */
    private function decodeEscapes(string $text): string
    {
        for ($round = 0; $round < 3; $round++) {
            $next = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $next = (string) preg_replace_callback(
                '/\\\\(?:u\{([0-9a-f]{1,6})\}|u([0-9a-f]{4})|x([0-9a-f]{2}))/i',
                static fn (array $m): string => (string) mb_chr((int) hexdec($m[3] ?? '' ?: ($m[2] ?? '' ?: $m[1])), 'UTF-8'),
                $next,
            );
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    private function percentDecoded(string $text): string
    {
        for ($round = 0; $round < 3; $round++) {
            $next = rawurldecode($text);
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        // "%20" in the middle of Turkish text gives broken bytes or control characters: not a problem by itself.
        $text = mb_check_encoding($text, 'UTF-8') ? $text : str_replace('?', ' ', mb_scrub($text, 'UTF-8'));

        return self::sub('/(?![\n\r\t])\p{Cc}/u', ' ', $text);
    }

    /**
     * @return array<string, string>
     */
    private static function digitMap(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::DIGIT_ZEROS as $zero) {
                for ($digit = 0; $digit < 10; $digit++) {
                    $map[(string) mb_chr($zero + $digit, 'UTF-8')] = (string) $digit;
                }
            }
        }

        return $map;
    }

    private static function lower(string $text): string
    {
        return mb_strtolower(strtr($text, ['İ' => 'i']));
    }

    private static function hit(string $pattern, string $text): bool
    {
        $result = preg_match($pattern, $text);
        if ($result === false) {
            throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());
        }

        return $result === 1;
    }

    private static function sub(string $pattern, string $replacement, string $text): string
    {
        return preg_replace($pattern, $replacement, $text)
            ?? throw new UnexpectedValueException('Market text check failed: '.preg_last_error_msg());
    }
}
