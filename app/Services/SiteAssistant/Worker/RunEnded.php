<?php

namespace App\Services\SiteAssistant\Worker;

use RuntimeException;

/** Ends the loop of AssistantWorker. `handOver`: the team takes the request; otherwise another run may. */
final class RunEnded extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $handOver = false)
    {
        parent::__construct('Assistant run ended: '.$reason);
    }
}
