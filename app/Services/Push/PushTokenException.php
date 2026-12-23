<?php

namespace App\Services\Push;

use RuntimeException;

/** No access token: nothing was sent, every device gets this result. */
final class PushTokenException extends RuntimeException
{
    public function __construct(public readonly PushResult $result)
    {
        parent::__construct('Push access token unavailable: '.$result->reason);
    }
}
