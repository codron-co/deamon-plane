<?php

namespace App\Services\Sites\Runtime;

use RuntimeException;

class SiteRuntimeException extends RuntimeException
{
    /**
     * The operation has no implementation yet; nothing was sent or changed.
     */
    public static function notYet(string $operation, string $slug): self
    {
        return new self((string) __('sites.runtime.not_yet', ['operation' => $operation, 'site' => $slug]));
    }
}
