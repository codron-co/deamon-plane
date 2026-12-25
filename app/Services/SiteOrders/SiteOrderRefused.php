<?php

namespace App\Services\SiteOrders;

use RuntimeException;

/** An order or payment that is not taken; `code` is what the caller of the webhook reads. */
final class SiteOrderRefused extends RuntimeException
{
    public function __construct(public readonly string $error, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function because(string $error, int $status = 422): self
    {
        return new self($error, (string) __('site_orders.refused.'.$error), $status);
    }
}
