<?php

namespace App\Services\AutomationMarket;

use RuntimeException;

/** An answer of the market API that is not a success; the message is Turkish and safe to show. */
final class MarketException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    private function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $errors
     */
    public static function validation(array $errors): self
    {
        return new self('validation_failed', $errors[0] ?? 'Gönderilen bilgiler geçersiz.', 422, $errors);
    }

    /**
     * @param  list<string>  $errors
     */
    public static function unsafe(array $errors): self
    {
        return new self('unsafe_content', 'Otomasyon otomatik kontrolden geçmedi.', 422, $errors);
    }

    public static function notFound(): self
    {
        return new self('not_found', 'Kayıt bulunamadı.', 404);
    }

    public static function forbidden(string $message): self
    {
        return new self('forbidden', $message, 403);
    }

    public static function limitReached(int $max): self
    {
        return new self('limit_reached', 'Bir site en çok '.$max.' otomasyon yayınlayabilir. Yenisi için birini yayından kaldırın.', 409);
    }

    public static function rateLimited(string $message): self
    {
        return new self('rate_limited', $message, 429);
    }
}
