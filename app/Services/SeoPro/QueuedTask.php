<?php

namespace App\Services\SeoPro;

/** A measurement the provider took into its queue and what it charged for that. */
final readonly class QueuedTask
{
    /** @param  float|null  $costUsd  null when the provider did not say; the estimate stays booked */
    public function __construct(public string $id, public ?float $costUsd) {}
}
