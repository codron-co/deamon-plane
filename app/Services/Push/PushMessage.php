<?php

namespace App\Services\Push;

final class PushMessage
{
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        public readonly int $expiresAt,
        public readonly string $collapseId,
    ) {}
}
