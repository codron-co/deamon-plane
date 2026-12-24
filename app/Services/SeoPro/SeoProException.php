<?php

namespace App\Services\SeoPro;

use RuntimeException;

/** An error answer of the SEO Pro site API; the message is Turkish and safe to show. */
final class SeoProException extends RuntimeException
{
    private function __construct(public readonly string $error, string $message, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function addonRequired(): self
    {
        return new self('addon_required', 'Bu özellik için Deamon SEO Pro eklentisi gerekir.', 403);
    }

    public static function notConfigured(): self
    {
        return new self('not_configured', 'Bu ölçüm şu anda açık değil.', 409);
    }

    public static function creditsExhausted(): self
    {
        return new self('credits_exhausted', 'Bu ayki kullanım hakkınız bu ölçüm için yeterli değil.', 402);
    }

    public static function budgetReached(): self
    {
        return new self('budget_reached', 'Ölçüm hizmeti bugünkü sınırına ulaştı. Yarın yeniden deneyin.', 503);
    }

    public static function validation(string $message): self
    {
        return new self('validation_failed', $message, 422);
    }

    public static function rateLimited(string $message = 'Çok fazla istek gönderildi. Biraz sonra yeniden deneyin.', int $retryAfter = 30): self
    {
        return new self('rate_limited', $message, 429, $retryAfter);
    }

    /** The engine replied without usable text; asking again would only cost again. */
    public static function noAnswer(): self
    {
        return new self('no_answer', 'Yanıt motoru bu soruya kullanılabilir bir yanıt vermedi.', 502);
    }

    public static function provider(string $message = 'Ölçüm sağlayıcısı şu anda yanıt vermedi. Biraz sonra yeniden deneyin.'): self
    {
        return new self('provider_error', $message, 502);
    }
}
