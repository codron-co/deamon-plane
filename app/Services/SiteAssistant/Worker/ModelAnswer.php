<?php

namespace App\Services\SiteAssistant\Worker;

use stdClass;

/** One answer of the model. Lives in memory only. */
final readonly class ModelAnswer
{
    /**
     * @param  list<stdClass>  $content  objects as received: a thinking block or an empty `{}` input must go back unchanged
     */
    public function __construct(
        public string $stopReason,
        public array $content,
        public ?ModelUsage $usage,
    ) {}

    /** @return list<stdClass> */
    public function toolCalls(): array
    {
        return array_values(array_filter($this->content, static fn (stdClass $block): bool => ($block->type ?? null) === 'tool_use'
            && is_string($block->id ?? null) && is_string($block->name ?? null)));
    }
}
