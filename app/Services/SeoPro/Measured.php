<?php

namespace App\Services\SeoPro;

/** A finished measurement and what the provider charged for it. */
final readonly class Measured
{
    /**
     * @param  array<string, mixed>  $data  fields of the answer to the site
     * @param  float|null  $costUsd  null when the provider did not say; the estimate stays booked
     */
    public function __construct(public array $data, public ?float $costUsd) {}
}
