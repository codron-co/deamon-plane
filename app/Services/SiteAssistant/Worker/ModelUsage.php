<?php

namespace App\Services\SiteAssistant\Worker;

/** Tokens of one answer as the provider billed them. */
final readonly class ModelUsage
{
    public function __construct(
        /** Not cached. */
        public int $input,
        /** All tokens written to the cache, the long-lived ones included. */
        public int $cacheWrite,
        public int $cacheRead,
        /** Thinking included. */
        public int $output,
        public int $cacheWriteLong = 0,
        public bool $usOnly = false,
    ) {}

    /** Null when the answer does not say what it used; the worst case then stays booked. */
    public static function from(mixed $usage): ?self
    {
        if (! is_object($usage) || ! self::count($usage->input_tokens ?? null) || ! self::count($usage->output_tokens ?? null)) {
            return null;
        }
        $write = $usage->cache_creation_input_tokens ?? 0;
        $read = $usage->cache_read_input_tokens ?? 0;
        $long = $usage->cache_creation->ephemeral_1h_input_tokens ?? 0;
        if (! self::count($write) || ! self::count($read) || ! self::count($long) || $long > $write) {
            return null;
        }

        return new self($usage->input_tokens, $write, $read, $usage->output_tokens, $long, ($usage->inference_geo ?? null) === 'us');
    }

    public function promptTokens(): int
    {
        return $this->input + $this->cacheWrite + $this->cacheRead;
    }

    private static function count(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }
}
