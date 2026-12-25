<?php

namespace App\Services\SiteOrders;

use RuntimeException;

/** A launch step that cannot go on by itself. The message is shown to the operator. */
final class StepFailed extends RuntimeException
{
    /** @param  array<string, string>  $with */
    public static function because(string $error, array $with = [], ?\Throwable $previous = null): self
    {
        return new self(self::text($error, $with), 0, $previous);
    }

    /**
     * Texts that are stored on the order. Always Turkish: a queue worker has no reader whose language it knows.
     *
     * @param  array<string, string>  $with
     */
    public static function text(string $error, array $with = []): string
    {
        return (string) trans('site_orders.errors.'.$error, $with, 'tr');
    }
}
