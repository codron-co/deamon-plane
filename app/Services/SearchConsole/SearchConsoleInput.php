<?php

namespace App\Services\SearchConsole;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Strict reading of the request bodies: an unknown field is refused, never ignored. */
final class SearchConsoleInput
{
    public const DIMENSIONS = ['date', 'query', 'page', 'device', 'country'];

    public const MAX_DAYS = 490;

    public const MAX_ROWS = 5000;

    /** A GET call carries nothing; the signature does not cover the address, so its query string is refused. */
    public static function nothing(Request $request): void
    {
        if ($request->getQueryString() !== null || $request->getContent() !== '') {
            throw SearchConsoleException::validation('Bu istek ek bilgi almaz.');
        }
    }

    /**
     * @return array{startDate: string, endDate: string, dimensions: list<string>, rowLimit: int, startRow: int}
     */
    public static function query(Request $request): array
    {
        $body = self::body($request, ['start_date', 'end_date', 'dimensions', 'row_limit', 'start_row']);

        $start = self::date($body['start_date'] ?? null);
        $end = self::date($body['end_date'] ?? null);
        if ($start === null || $end === null) {
            throw SearchConsoleException::validation('Başlangıç ve bitiş tarihi YYYY-AA-GG biçiminde olmalı.');
        }
        if ($start->gt($end) || $end->gt(Carbon::today())) {
            throw SearchConsoleException::validation('Bitiş tarihi başlangıçtan önce ya da gelecekte olamaz.');
        }
        if ($start->diffInDays($end) > self::MAX_DAYS) {
            throw SearchConsoleException::validation('Tarih aralığı en çok '.self::MAX_DAYS.' gün olabilir.');
        }

        $dimensions = $body['dimensions'] ?? [];
        if (! is_array($dimensions) || ! array_is_list($dimensions) || count($dimensions) > 3
            || array_filter($dimensions, static fn (mixed $dimension): bool => ! in_array($dimension, self::DIMENSIONS, true)) !== []
            || count(array_unique($dimensions)) !== count($dimensions)) {
            throw SearchConsoleException::validation('Kırılım listesi geçersiz.');
        }

        $limit = $body['row_limit'] ?? 1000;
        $offset = $body['start_row'] ?? 0;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_ROWS || ! is_int($offset) || $offset < 0) {
            throw SearchConsoleException::validation('Satır sayısı 1 ile '.self::MAX_ROWS.' arasında olmalı.');
        }

        return [
            'startDate' => $start->format('Y-m-d'),
            'endDate' => $end->format('Y-m-d'),
            'dimensions' => $dimensions,
            'rowLimit' => $limit,
            'startRow' => $offset,
        ];
    }

    public static function url(Request $request): string
    {
        $url = self::body($request, ['url'])['url'] ?? null;
        if (! is_string($url) || strlen($url) > 2048 || ! str_starts_with($url, 'https://') || preg_match('//u', $url) !== 1) {
            throw SearchConsoleException::validation('Adres https:// ile başlamalı.');
        }

        // Google reads "https://site.tr" as its home page.
        return parse_url($url, PHP_URL_PATH) === null && ! str_contains($url, '?') && ! str_contains($url, '#') ? $url.'/' : $url;
    }

    /** Only the sitemap index the CMS serves; its section files are listed in it. */
    public static function sitemap(Request $request): string
    {
        $url = self::url($request);
        if (preg_match('#\Ahttps://[a-z0-9.\-]+/sitemap\.xml\z#', $url) !== 1) {
            throw SearchConsoleException::validation('Yalnız sitenin /sitemap.xml adresi gönderilebilir.');
        }

        return $url;
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private static function body(Request $request, array $allowed): array
    {
        $body = json_decode($request->getContent(), true, 4);
        if (! is_array($body) || $request->getQueryString() !== null) {
            throw SearchConsoleException::validation('Gönderilen bilgiler okunamadı.');
        }
        if (array_diff(array_map(strval(...), array_keys($body)), $allowed) !== []) {
            throw SearchConsoleException::validation('İstekte bilinmeyen bir alan var.');
        }

        return $body;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return Carbon::parse($value)->startOfDay();
    }
}
