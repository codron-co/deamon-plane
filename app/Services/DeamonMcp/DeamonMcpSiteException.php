<?php

namespace App\Services\DeamonMcp;

use RuntimeException;

/**
 * A site could not be linked or called. `reason` is a stable code; `siteError` is the OAuth
 * `error` the site answered (if any). Never carries a token.
 */
final class DeamonMcpSiteException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $description = '',
        public readonly string $siteError = '',
    ) {
        parent::__construct($description !== '' ? $description : $reason);
    }

    /** The site rejected the grant itself (not a network or server fault). */
    public function isGrantRejected(): bool
    {
        return in_array($this->siteError, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true);
    }
}
