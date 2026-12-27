<?php

namespace App\Services\SearchConsole;

use RuntimeException;

/** An error answer of the Search Console site API; the message is Turkish and safe to show. */
final class SearchConsoleException extends RuntimeException
{
    private function __construct(public readonly string $error, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notConnected(): self
    {
        return new self('not_connected', 'Google Search Console bağlantısı şu anda yok.', 409);
    }

    public static function propertyMissing(): self
    {
        return new self('property_missing', 'Bu sitenin alan adı için doğrulanmış bir Search Console mülkü bulunamadı.', 404);
    }

    public static function addonRequired(): self
    {
        return new self('addon_required', 'Bu özellik için Deamon SEO+ eklentisi gerekir.', 403);
    }

    public static function writeNotAllowed(): self
    {
        return new self('write_not_allowed', 'Google bağlantısının site haritası gönderme izni yok.', 409);
    }

    public static function validation(string $message): self
    {
        return new self('validation_failed', $message, 422);
    }

    public static function rateLimited(string $message = 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.'): self
    {
        return new self('rate_limited', $message, 429);
    }

    /** Plane could not check the site's host; the same temporary code as a silent Google. */
    public static function siteUnreachable(): self
    {
        return new self('google_error', 'Sitenize şu anda ulaşılamadığı için alan adı doğrulanamadı. Biraz sonra yeniden deneyin.', 502);
    }

    public static function google(): self
    {
        return new self('google_error', 'Google şu anda yanıt vermedi. Biraz sonra yeniden deneyin.', 502);
    }
}
