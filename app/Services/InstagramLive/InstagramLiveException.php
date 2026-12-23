<?php

namespace App\Services\InstagramLive;

use RuntimeException;

/** A refusal with the code and HTTP status the site gets. Never carries a Meta message or address: both can hold a token. */
final class InstagramLiveException extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($error);
    }

    public static function notConfigured(): self
    {
        return new self('not_configured', 503);
    }

    public static function lost(): self
    {
        return new self('connection_lost', 409);
    }

    public static function unavailable(): self
    {
        return new self('meta_unavailable', 502, 300);
    }
}
