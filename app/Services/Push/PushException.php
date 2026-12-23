<?php

namespace App\Services\Push;

use RuntimeException;

/** A refused call of the site API; the message is the error code of the contract. */
final class PushException extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($error);
    }
}
