<?php

namespace App\Services\SeoPro\Providers;

/** Provider output is foreign text: every value gets its type and size here, or becomes null. */
final class Clean
{
    /** One line of plain text. */
    public static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', mb_scrub($value, 'UTF-8'))) : '';

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** Text that keeps its line breaks. */
    public static function paragraphs(mixed $value, int $max): string
    {
        $text = is_string($value) ? str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8')) : '';

        return mb_substr(trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text)), 0, $max);
    }

    /** An http(s) address without login data; anything else (javascript:, data:, relative) is nothing. */
    public static function url(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x20\x7F"<>\\\\]/', $value) === 1) {
            return null;
        }
        $parts = parse_url($value);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && self::domain($parts['host'] ?? null) !== null && ! isset($parts['user']) && ! isset($parts['pass'])
            ? $value
            : null;
    }

    public static function domain(mixed $value): ?string
    {
        $domain = is_string($value) ? mb_strtolower(rtrim($value, '.')) : '';

        return strlen($domain) <= 253 && preg_match('/\A[\p{L}\p{N}](?:[\p{L}\p{N}._-]*[\p{L}\p{N}])?\z/u', $domain) === 1 && str_contains($domain, '.') ? $domain : null;
    }

    public static function whole(mixed $value, int $max = 2_000_000_000): ?int
    {
        $number = self::number($value, (float) $max);

        return $number === null ? null : (int) min($max, round($number));
    }

    /** Not negative and finite. */
    public static function number(mixed $value, float $max = 1e15): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) && $number >= 0 && $number <= $max ? $number : null;
    }

    public static function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[ T]|\z)/', $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return $part[1].'-'.$part[2].'-'.$part[3];
    }

    /** @return list<array<mixed>> */
    public static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    public static function now(): string
    {
        return now()->toIso8601String();
    }
}
