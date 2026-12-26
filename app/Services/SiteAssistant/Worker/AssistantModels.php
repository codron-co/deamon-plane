<?php

namespace App\Services\SiteAssistant\Worker;

use InvalidArgumentException;

/**
 * The models the worker may use, with their prices: the only price table of the assistant. A model that is
 * not here is not called. Dollars per million tokens = millionths of a dollar per token.
 *
 * Source: https://platform.claude.com/docs/en/about-claude/pricing (read 26.12.2026).
 */
final class AssistantModels
{
    public const DEFAULT = 'claude-sonnet-5-6';

    /** US-only inference costs this much more; the worker does not ask for it, a workspace default could. */
    private const US_FACTOR = 1.1;

    /**
     * `long`: prices of a prompt over `long_from` tokens, cached ones counted.
     *
     * @var array<string, array{name: string, effort: string, prices: array<string, float>, long_from?: int, long?: array<string, float>}>
     */
    private const MODELS = [
        'claude-haiku-5-5' => [
            'name' => 'Claude Haiku 5.5', 'effort' => 'medium',
            'prices' => ['input' => 0.10, 'write_5m' => 0.125, 'write_1h' => 0.20, 'read' => 0.01, 'output' => 0.50],
            'long_from' => 100_000,
            'long' => ['input' => 0.50, 'write_5m' => 0.625, 'write_1h' => 1.00, 'read' => 0.05, 'output' => 2.50],
        ],
        'claude-sonnet-5-6' => [
            'name' => 'Claude Sonnet 5.6', 'effort' => 'medium',
            'prices' => ['input' => 2.00, 'write_5m' => 2.50, 'write_1h' => 4.00, 'read' => 0.10, 'output' => 10.00],
        ],
        'claude-opus-5-6' => [
            'name' => 'Claude Opus 5.6', 'effort' => 'medium',
            'prices' => ['input' => 4.00, 'write_5m' => 5.00, 'write_1h' => 8.00, 'read' => 0.20, 'output' => 20.00],
        ],
    ];

    /** @return array<string, string> id => name */
    public static function names(): array
    {
        return array_map(static fn (array $model): string => $model['name'], self::MODELS);
    }

    public static function knows(string $model): bool
    {
        return isset(self::MODELS[$model]);
    }

    public static function effort(string $model): string
    {
        return self::model($model)['effort'];
    }

    /** The most a call can cost: the whole prompt written to the cache, the whole answer used, US prices. */
    public static function worstMicros(string $model, int $promptTokens, int $maxOutput): int
    {
        $prices = self::prices($model, $promptTokens);

        return self::whole(($promptTokens * $prices['write_5m'] + $maxOutput * $prices['output']) * self::US_FACTOR);
    }

    public static function costMicros(string $model, ModelUsage $usage): int
    {
        $prices = self::prices($model, $usage->promptTokens());

        return self::whole((
            $usage->input * $prices['input']
            + ($usage->cacheWrite - $usage->cacheWriteLong) * $prices['write_5m']
            + $usage->cacheWriteLong * $prices['write_1h']
            + $usage->cacheRead * $prices['read']
            + $usage->output * $prices['output']
        ) * ($usage->usOnly ? self::US_FACTOR : 1));
    }

    /** @return array<string, float> */
    private static function prices(string $model, int $promptTokens): array
    {
        $row = self::model($model);

        return isset($row['long_from'], $row['long']) && $promptTokens > $row['long_from'] ? $row['long'] : $row['prices'];
    }

    /** @return array{name: string, effort: string, prices: array<string, float>, long_from?: int, long?: array<string, float>} */
    private static function model(string $model): array
    {
        return self::MODELS[$model] ?? throw new InvalidArgumentException('This model has no price and is not used.');
    }

    /** Rounded up, without the last digits of a float turning 5 into 6. */
    private static function whole(float $micros): int
    {
        return (int) ceil(round($micros, 3));
    }
}
