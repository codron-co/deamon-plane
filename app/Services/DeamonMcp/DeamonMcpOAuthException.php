<?php

namespace App\Services\DeamonMcp;

use RuntimeException;

/**
 * OAuth error answer (RFC 6749 §5.2 / RFC 7591 §3.2.2): `error` code, description, HTTP status.
 */
final class DeamonMcpOAuthException extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description = '',
        public readonly int $status = 400,
    ) {
        parent::__construct($description !== '' ? $description : $error);
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
