<?php

namespace App\Services\SiteAssistant\Worker;

use RuntimeException;

/** A model call without a usable answer. Carries Plane's own code only, never the provider's text. */
final class ModelFailure extends RuntimeException
{
    /** Busy, down or not reached: worth another try. */
    public const PASSING = 'passing';

    /** Key, balance, spend limit, access: the same for every request until a person looks at it. */
    public const ACCOUNT = 'account';

    /** This request cannot be sent like this. */
    public const REQUEST = 'request';

    public function __construct(
        public readonly string $error,
        public readonly string $kind,
        /** False only when it is certain that nothing was charged. */
        public readonly bool $maybeCharged,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct('Model call failed: '.$error);
    }
}
