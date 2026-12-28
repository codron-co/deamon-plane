<?php

namespace App\Services\SeoPro;

use RuntimeException;

/**
 * A provider did not deliver. `code` is one of Plane's own short codes, never the provider's text,
 * which could quote the key or the question.
 */
final class ProviderException extends RuntimeException
{
    /** An answer engine worked and was paid, but there is no text. */
    public const EMPTY_ANSWER = 'empty_answer';

    /**
     * @param  float|null  $costUsd  what the failed call cost; null when nobody knows, so the estimate stays booked
     * @param  bool  $final  a queued task is over without a result; asking for it again will not help
     */
    public function __construct(public readonly string $error, public readonly ?float $costUsd = 0.0, public readonly bool $final = false)
    {
        parent::__construct($error);
    }
}
