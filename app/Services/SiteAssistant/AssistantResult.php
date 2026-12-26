<?php

namespace App\Services\SiteAssistant;

/**
 * Outcome of one signed call. `error` is a code of the contract or one of Plane's own; the body of
 * the answer never gets into it.
 */
final class AssistantResult
{
    /** The CMS has no such endpoint: older version, or the module is off (Site health tells which). */
    public const NOT_THERE = 'not_there';

    /** @param  array<string, mixed>  $data  allowlisted */
    private function __construct(
        public readonly bool $ok,
        public readonly array $data = [],
        public readonly ?string $error = null,
        public readonly ?int $retryAfter = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function success(array $data): self
    {
        return new self(true, $data);
    }

    /** @param  array<string, mixed>  $data */
    public static function failure(string $error, ?int $retryAfter = null, array $data = []): self
    {
        return new self(false, $data, $error, $retryAfter);
    }
}
