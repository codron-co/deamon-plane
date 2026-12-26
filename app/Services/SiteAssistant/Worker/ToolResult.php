<?php

namespace App\Services\SiteAssistant\Worker;

/** What came back from one tool call on the site. Lives in memory only. */
final readonly class ToolResult
{
    /** The site answered, with a result or an error the model can read. */
    public const ANSWERED = 'answered';

    /** No answer: the call may or may not have taken effect. */
    public const UNKNOWN = 'unknown';

    /** The key does not open the request any more. */
    public const LOST = 'lost';

    public function __construct(public string $state, public string $text, public bool $isError) {}

    public function succeeded(): bool
    {
        return $this->state === self::ANSWERED && ! $this->isError;
    }
}
