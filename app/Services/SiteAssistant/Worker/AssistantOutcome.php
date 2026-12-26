<?php

namespace App\Services\SiteAssistant\Worker;

use App\Models\SiteAssistantRun;

/** What a run came to. The text of the request is for the measuring command and stays in memory. */
final readonly class AssistantOutcome
{
    public function __construct(
        /** Null: nothing was started (`reason` says why). */
        public ?SiteAssistantRun $run,
        public ?string $reason = null,
        public ?string $requestText = null,
    ) {}
}
