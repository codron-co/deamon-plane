<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;

/** Perplexity Agent API; the older Sonar chat completions ended on 27.09.2026. */
final class PerplexityEngine implements AnswerEngine
{
    private const API = 'https://api.perplexity.ai/v1/';

    public function __construct(private readonly SeoProProvider $account) {}

    /** The list proves the key only; Perplexity has no call that shows the balance. */
    public function check(): void
    {
        ProviderHttp::send(self::API.'models', $this->headers(), timeout: ProviderHttp::CHECK_TIMEOUT);
    }

    public function ask(string $question): Measured
    {
        $model = $this->account->modelName();
        $answer = ProviderHttp::send(self::API.'agent', $this->headers(), [
            'model' => $model,
            'instructions' => EngineAnswer::INSTRUCTION,
            'input' => $question,
            'store' => false,
            'max_output_tokens' => EngineAnswer::MAX_TOKENS,
            // One step only searches; the answer needs another.
            'max_steps' => EngineAnswer::MAX_SEARCHES + 1,
            'language_preference' => 'tr',
            'tools' => [['type' => 'web_search', 'user_location' => ['country' => 'TR']]],
        ]);

        $text = '';
        $results = [];
        foreach (Clean::rows($answer['output'] ?? null) as $item) {
            if (($item['type'] ?? null) === 'search_results') {
                array_push($results, ...Clean::rows($item['results'] ?? null));
            }
            if (($item['type'] ?? null) === 'message') {
                foreach (Clean::rows($item['content'] ?? null) as $part) {
                    $text .= ($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null) ? $part['text'] : '';
                }
            }
        }

        // The results are everything it found; [3] or [web:3] in the text names the used ones.
        preg_match_all('/\[(?:web:)?(\d{1,3})\]/', $text, $marks);
        $used = array_filter($results, static fn (array $row): bool => is_scalar($row['id'] ?? null) && in_array((string) $row['id'], $marks[1], true));

        return EngineAnswer::make(
            $text,
            array_map(static fn (array $row): array => [$row['url'] ?? null, $row['title'] ?? null], array_values($used ?: $results)),
            $model,
            Clean::number($answer['usage']['cost']['total_cost'] ?? null, 100),
        );
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->account->secret];
    }
}
