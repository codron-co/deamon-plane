<?php

namespace App\Services\SeoPro;

use App\Models\SeoProProvider;
use Illuminate\Http\Request;

/** Strict reading of the request bodies: an unknown field is refused, never ignored. */
final class SeoProInput
{
    public const MAX_KEYWORDS = 200;

    public const MAX_BACKLINKS = 500;

    /** A GET call carries nothing; the signature does not cover the address, so its query string is refused. */
    public static function nothing(Request $request): void
    {
        if ($request->getQueryString() !== null || $request->getContent() !== '') {
            throw SeoProException::validation('Bu istek ek bilgi almaz.');
        }
    }

    /** @return array{request_id: string, params: array{seeds: list<string>, limit: int}} */
    public static function keywords(Request $request): array
    {
        $body = self::body($request, ['seeds', 'limit']);
        $seeds = $body['seeds'] ?? null;
        if (! is_array($seeds) || ! array_is_list($seeds) || $seeds === [] || count($seeds) > 5) {
            throw SeoProException::validation('1 ile 5 arasında kelime gönderin.');
        }
        $seeds = array_values(array_unique(array_map(static fn (mixed $seed): string => self::text($seed, 80, 'Kelime'), $seeds)));

        return self::request($body, ['seeds' => $seeds, 'limit' => self::whole($body['limit'] ?? null, 1, self::MAX_KEYWORDS, 'Satır sayısı')]);
    }

    /** @return array{request_id: string, params: array{keyword: string, device: string}, speed: 'live'|'queued'|null} speed: null = not sent */
    public static function rank(Request $request): array
    {
        $body = self::body($request, ['keyword', 'device', 'speed']);
        // An older CMS does not know the field; see SeoPro::rank().
        $speed = array_key_exists('speed', $body) ? self::choice($body['speed'], ['live', 'queued'], 'Ölçüm hızı') : null;

        return self::request($body, ['keyword' => self::keyword($body), 'device' => self::choice($body['device'] ?? null, ['desktop', 'mobile'], 'Cihaz')])
            + ['speed' => match ($speed) {
                null => null,
                'queued' => 'queued',
                default => 'live',
            }];
    }

    /** @return array{request_id: string, params: array{limit: int}} */
    public static function backlinks(Request $request): array
    {
        $body = self::body($request, ['limit']);

        return self::request($body, ['limit' => self::whole($body['limit'] ?? null, 1, self::MAX_BACKLINKS, 'Satır sayısı')]);
    }

    /** @return array{request_id: string, params: array{keyword: string, lat: float, lng: float, zoom: int, place_id: string|null, name: string|null}} */
    public static function mapPoint(Request $request): array
    {
        $body = self::body($request, ['keyword', 'lat', 'lng', 'zoom', 'place_id', 'name']);
        $placeId = $body['place_id'] ?? null;
        if ($placeId !== null && (! is_string($placeId) || preg_match('/\A[A-Za-z0-9_-]{5,255}\z/', $placeId) !== 1)) {
            throw SeoProException::validation('İşletme kimliği geçersiz.');
        }
        $name = isset($body['name']) ? self::text($body['name'], 200, 'İşletme adı') : null;
        if ($placeId === null && $name === null) {
            throw SeoProException::validation('İşletme kimliği ya da adı gerekli.');
        }

        return self::request($body, [
            'keyword' => self::keyword($body),
            'lat' => self::degrees($body['lat'] ?? null, 90),
            'lng' => self::degrees($body['lng'] ?? null, 180),
            'zoom' => self::whole($body['zoom'] ?? null, 10, 17, 'Yakınlık'),
            'place_id' => $placeId,
            'name' => $name,
        ]);
    }

    /** @return array{request_id: string, params: array{engine: string, question: string}} */
    public static function question(Request $request): array
    {
        $body = self::body($request, ['engine', 'question']);

        return self::request($body, [
            'engine' => self::choice($body['engine'] ?? null, SeoProProvider::ENGINES, 'Yanıt motoru'),
            'question' => self::text($body['question'] ?? null, 300, 'Soru'),
        ]);
    }

    /** @return array{request_id: string, params: array{url: string, strategy: string}} */
    public static function page(Request $request): array
    {
        $body = self::body($request, ['url', 'strategy']);
        $url = $body['url'] ?? null;
        if (! is_string($url) || strlen($url) > 2048 || ! str_starts_with($url, 'https://') || preg_match('//u', $url) !== 1) {
            throw SeoProException::validation('Adres https:// ile başlamalı.');
        }

        return self::request($body, ['url' => $url, 'strategy' => self::choice($body['strategy'] ?? null, ['mobile', 'desktop'], 'Cihaz')]);
    }

    /**
     * @template T of array
     *
     * @param  array<string, mixed>  $body
     * @param  T  $params
     * @return array{request_id: string, params: T}
     */
    private static function request(array $body, array $params): array
    {
        $id = $body['request_id'] ?? null;
        if (! is_string($id) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id) !== 1) {
            throw SeoProException::validation('İstek kimliği geçersiz.');
        }

        return ['request_id' => strtolower($id), 'params' => $params];
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private static function body(Request $request, array $allowed): array
    {
        $body = json_decode($request->getContent(), true, 4);
        if (! is_array($body) || $request->getQueryString() !== null) {
            throw SeoProException::validation('Gönderilen bilgiler okunamadı.');
        }
        if (array_diff(array_map(strval(...), array_keys($body)), ['request_id', ...$allowed]) !== []) {
            throw SeoProException::validation('İstekte bilinmeyen bir alan var.');
        }

        return $body;
    }

    /** @param  array<string, mixed>  $body */
    private static function keyword(array $body): string
    {
        $keyword = self::text($body['keyword'] ?? null, 120, 'Kelime');
        // Search operators multiply the provider's price by five and say nothing about a rank.
        if (preg_match('/(?:^|[\s("+-])(?:site|cache|related|info|link|filetype|ext|define|inurl|intitle|intext|inanchor|allinurl|allintitle|allintext|allinanchor|id):/iu', $keyword) === 1) {
            throw SeoProException::validation('Kelimede site: gibi arama komutları kullanılamaz.');
        }

        return $keyword;
    }

    private static function text(mixed $value, int $max, string $label): string
    {
        if (! is_string($value) || preg_match('//u', $value) !== 1) {
            throw SeoProException::validation($label.' geçersiz.');
        }
        $value = trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $value));
        if ($value === '' || mb_strlen($value) > $max) {
            throw SeoProException::validation($label.' 1 ile '.$max.' karakter arasında olmalı.');
        }

        return $value;
    }

    private static function whole(mixed $value, int $min, int $max, string $label): int
    {
        return is_int($value) && $value >= $min && $value <= $max
            ? $value
            : throw SeoProException::validation($label.' '.$min.' ile '.$max.' arasında olmalı.');
    }

    /** @param  list<string>  $choices */
    private static function choice(mixed $value, array $choices, string $label): string
    {
        return is_string($value) && in_array($value, $choices, true) ? $value : throw SeoProException::validation($label.' geçersiz.');
    }

    private static function degrees(mixed $value, int $max): float
    {
        return (is_int($value) || is_float($value)) && abs($value) <= $max
            ? round((float) $value, 6)
            : throw SeoProException::validation('Konum geçersiz.');
    }
}
