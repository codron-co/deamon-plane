<?php

namespace App\Services\Push;

use Illuminate\Support\Carbon;

final class PushResult
{
    /**
     * @param  Carbon|null  $goneSince  a device that registered again after this moment is kept
     * @param  int  $retryAfter  minutes to wait at least before trying again
     */
    public function __construct(
        public readonly PushOutcome $outcome,
        public readonly string $reason = '',
        public readonly ?Carbon $goneSince = null,
        public readonly int $retryAfter = 1,
    ) {}

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, self> the same result for every device
     */
    public static function all(array $tokens, self $result): array
    {
        return array_fill_keys(array_keys($tokens), $result);
    }

    /** @return array{i: int, status: string, reason: string, gone_since: int|null, retry_after: int|null} */
    public function row(int $index): array
    {
        return [
            'i' => $index,
            'status' => $this->outcome->value,
            'reason' => $this->reason,
            'gone_since' => $this->goneSince?->getTimestamp(),
            'retry_after' => $this->outcome === PushOutcome::Retry ? $this->retryAfter : null,
        ];
    }
}
