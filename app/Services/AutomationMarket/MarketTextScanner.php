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

    /** Endings that count after any name, "x.com" and "163.com" included. */
    private const MAIN_TLDS = ['com', 'net', 'org', 'tr', 'co', 'io'];

    /** Other endings, any letter case; the name before them needs two characters and a letter ("1.si", "T.C.İstanbul" are text). */
    private const TLDS = [
        'edu', 'gov', 'mil', 'int', 'info', 'biz', 'name', 'pro', 'mobi', 'app', 'dev', 'web',
        'xyz', 'online', 'site', 'store', 'shop', 'cloud', 'tech', 'space', 'website', 'click', 'link', 'live', 'life',
        'club', 'vip', 'top', 'icu', 'fun', 'page', 'blog', 'email', 'host', 'press', 'agency', 'digital', 'media',
        'network', 'group', 'company', 'solutions', 'services', 'center', 'world', 'today', 'news', 'zone', 'run',
        'bet', 'casino', 'poker', 'buzz', 'cyou', 'cfd', 'sbs', 'rest', 'bar', 'monster', 'quest', 'support', 'help',
        'istanbul', 'ist', 'bel', 'k12', 'zip', 'mov', 'lol', 'wtf', 'ink', 'one', 'work', 'works', 'team', 'studio',
        'uk', 'eu', 'us', 'ru', 'ua', 'ai', 'me', 'tv', 'cc', 'gg', 'ly', 'gl', 'to', 'sh', 'fm', 'ws',
        'pw', 'tk', 'ga', 'cf', 'gq', 'ml', 'de', 'fr', 'nl', 'es', 'pt', 'pl', 'cz', 'sk', 'ro', 'bg', 'gr',
        'hu', 'rs', 'hr', 'si', 'se', 'dk', 'fi', 'ee', 'lt', 'lv', 'ch', 'ie', 'ca', 'mx', 'br', 'ar', 'cl',
        'cn', 'jp', 'kr', 'hk', 'tw', 'sg', 'my', 'ph', 'vn', 'id', 'pk', 'ir', 'iq', 'sa', 'ae', 'qa', 'kw', 'sy',
        'ge', 'am', 'kz', 'uz', 'tm', 'kg', 'by', 'md', 'mk', 'ba', 'cy', 'il', 'eg', 'ng', 'ke', 'za', 'au', 'nz',
        'st', 'vc', 'gd', 'im', 'nu', 'tl', 'cx', 'ax', 'li', 'lc', 'pe', 'ma', 'tn', 'dz', 'xn--[a-z0-9-]+',
    ];

    /** Endings that are also Turkish words or suffixes: "Bitti.Ve sonra" is a missing space, "x.ve" is an address. */
    private const WORD_TLDS = ['ve', 'al', 'ad', 'at', 'az', 'ne', 'su', 'is', 'as', 'an', 'ki', 'la', 'na', 'ye', 'et', 'mu', 'so', 'in', 'it', 'be'];

    /** Look-alike letters of other alphabets and the Turkish letters people swap for ASCII. */
    private const LOOKALIKES = [
        'а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'е' => 'e', 'ё' => 'e', 'һ' => 'h', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'к' => 'k',
        'ӏ' => 'l', 'м' => 'm', 'н' => 'h', 'п' => 'n', 'о' => 'o', 'р' => 'p', 'ԛ' => 'q', 'г' => 'r', 'ѕ' => 's', 'т' => 't', 'ц' => 'u',
        'ѵ' => 'v', 'ԝ' => 'w', 'х' => 'x', 'у' => 'y', 'А' => 'a', 'В' => 'b', 'С' => 'c', 'Е' => 'e', 'Ё' => 'e', 'Н' => 'h', 'І' => 'i',
        'Ј' => 'j', 'К' => 'k', 'М' => 'm', 'О' => 'o', 'Р' => 'p', 'Ѕ' => 's', 'Т' => 't', 'Х' => 'x', 'У' => 'y',
        'α' => 'a', 'β' => 'b', 'ϲ' => 'c', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'μ' => 'm', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p',
        'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ω' => 'w', 'Α' => 'a', 'Β' => 'b', 'Ε' => 'e', 'Ζ' => 'z', 'Η' => 'h', 'Ι' => 'i', 'Κ' => 'k',
        'Μ' => 'm', 'Ν' => 'n', 'Ο' => 'o', 'Ρ' => 'p', 'Τ' => 't', 'Υ' => 'y', 'Χ' => 'x', 'օ' => 'o', 'ո' => 'n', 'ս' => 'u', 'հ' => 'h',
        'ı' => 'i', 'İ' => 'i', 'ɑ' => 'a', 'ɡ' => 'g', 'ɩ' => 'i', 'ʟ' => 'l', 'ᴄ' => 'c', 'ᴏ' => 'o', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴛ' => 't', 'ʀ' => 'r',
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
            $forms[] = strtr($plain, self::LOOKALIKES);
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
        if (self::hit('~\bhttps?\s*:|[a-z][a-z0-9+.\-]*\s*:\s*[/\\\\]\s*[/\\\\]|(?<![:/])//[\p{L}\p{N}]|(?<![\p{L}\p{N}])www\s*\.|\b(?:javascript|vbscript|mailto)\s*:|\bdata:[a-z]+/|\b(?:wa|t)\.me\b~iu', $text)) {
            return true;
        }

        $start = '(?<![\p{L}\p{N}_])';
        $end = '(?![\p{L}\p{N}_\-])';
        $name = '(?=[\p{L}\p{N}_\-]*\p{L})[\p{L}\p{N}][\p{L}\p{N}_\-]{1,62}';
        if (self::hit('~'.$start.'[\p{L}\p{N}][\p{L}\p{N}_\-]{0,62}\.(?:'.implode('|', self::MAIN_TLDS).')'.$end.'~iu', $text)
            || self::hit('~'.$start.$name.'\.(?:'.implode('|', self::TLDS).')'.$end.'~iu', $text)) {
            return true;
        }

        // "Bitti.Ve" is a missing space; "ornek.ve", "ORNEK.VE" and "ornek.Ve/x" are addresses. "Sip.No" is an abbreviation.
        $words = implode('|', self::WORD_TLDS);
        if (self::hit('~'.$start.$name.'\.(?:(?:'.$words.')|(?:'.strtoupper($words).'))'.$end.'~u', $text)
            || self::hit('~'.$start.$name.'\.(?:'.$words.'|no)/~iu', $text)) {
            return true;
        }

        // Cyrillic country endings, and a public IPv4 address.
        return self::hit('~'.$start.$name.'\.(?:рф|рус|укр|бел|срб|бг|онлайн|сайт)'.$end.'~iu', $text)
            || self::hit('/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?![\d.,]*\d)/', $text);
    }

    private function hasPhone(string $text): bool
    {
        $s = self::SEP;
        $any = '[\s.,\-()\/_*|;~\']{0,3}';

        $patterns = [
            // Turkish, 0 and the area code together: the rest in any grouping.
            '/(?<!\d)0[2-58]\d\d(?:'.$any.'\d){7}(?!\d)/u',
            // 0 / 90 / +90 / 0090 apart from the area code. No comma here: "0, 250, 500, 1000" is a price list.
            '/(?<!\d)(?:\+?\s*90|00\s*90|0)'.$s.'0?[2-58]\d\d(?:'.$s.'\d){7}(?!\d)/u',
            // The same, every digit apart.
            '/(?<!\d)(?:9[\s.,\-_]{1,3})?0[\s.,\-_]{1,3}[2-58](?:[\s.,\-_]{1,3}\d){9}(?![\s.,\-_]{0,3}\d)/u',
            // Mobile without the leading 0.
            '/(?<![\d.,])5\d\d'.$any.'\d{3}'.$any.'\d{2}'.$any.'\d{2}(?!\d)/u',
            // Landline without the leading 0, written as a phone number.
            '/(?<![\d.,])(?:[2-48]\d\d[ \-]\d{3}[ \-]\d{2}[ \-]\d{2}|\([2-58]\d\d\)\s*\d{3}[ \-.]?\d{2}[ \-.]?\d{2})(?![\d.,]*\d)/u',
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
        return self::hit('~</?[a-z][^<>]*>|</?(?:a|b|i|u|p|br|hr|div|span|img|svg|math|script|style|iframe|object|embed|form|input|button|link|meta|base|video|audio|body|html|table|template|details|marquee)(?![\p{L}\p{N}])|<!--|<!\[|<!doctype|\bon(?:error|load|click|mouseover|focus)\s*=~iu', $text);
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
        $text = self::sub('/(?<=[\p{L}\p{N}])\s+(?:dot|nokta)\s+(?=(?:com|net|org|info|biz|co|io|tr|shop|store|online|site|xyz)(?![\p{L}\p{N}]))/iu', '.', $text);

        // "ornek .com", "ornek . com", "ornek.\ncom"
        $text = self::sub('/(?<=[\p{L}\p{N}])\s+\.\s*(?=(?:com|net|org|info|biz|co|io|tr|shop|store|online|site|xyz)(?![\p{L}\p{N}]))/iu', '.', $text);

        return self::sub('/(?<=[\p{L}\p{N}])\.\s+(?=(?:com|org)(?![\p{L}\p{N}]))/u', '.', $text);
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
