<?php

namespace App\Services\Scraper;

use RuntimeException;

/**
 * A refused ledger operation. `error` is the machine code the worker / panel sees;
 * `balance` is set for insufficient_credits (402).
 */
final class ScraperException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $balance
     */
    public function __construct(
        public readonly string $error,
        string $message = '',
        public readonly int $status = 422,
        public readonly ?array $balance = null,
    ) {
        parent::__construct($message !== '' ? $message : $error);
    }

    /**
     * @param  array<string, mixed>  $balance
     */
    public static function insufficient(array $balance): self
    {
        return new self('insufficient_credits', 'Not enough scraping credits.', 402, $balance);
    }
}
