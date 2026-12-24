<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;

/**
 * Gemini generateContent with Google Search grounding. Off until a Super Admin turns it on:
 * Google's terms restrict storing and collecting grounded results (docs/modules/seo-pro.md).
 */
final class GeminiEngine implements AnswerEngine
{
    private const API = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const REDIRECT_HOST = 'vertexaisearch.cloud.google.com';

    public function __construct(private readonly SeoProProvider $account) {}

    public function check(): void
    {
        ProviderHttp::send(self::API.rawurlencode($this->account->modelName()), $this->headers(), timeout: ProviderHttp::CHECK_TIMEOUT);
    }

    public function ask(string $question): Measured
    {
        $model = $this->account->modelName();
        $answer = ProviderHttp::send(self::API.rawurlencode($model).':generateContent', $this->headers(), [
            'systemInstruction' => ['parts' => [['text' => EngineAnswer::INSTRUCTION]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $question]]]],
            'tools' => [['google_search' => (object) []]],
            'generationConfig' => [
                'maxOutputTokens' => EngineAnswer::MAX_TOKENS,
                // The least each model takes: flash-lite knows minimal, the others start at low.
                'thinkingConfig' => ['thinkingLevel' => str_contains($model, 'flash-lite') ? 'minimal' : 'low'],
            ],
        ]);

        $candidate = Clean::rows($answer['candidates'] ?? null)[0] ?? [];
        $text = '';
        foreach (Clean::rows($candidate['content']['parts'] ?? null) as $part) {
            if (is_string($part['text'] ?? null) && ($part['thought'] ?? null) !== true) {
                $text .= $part['text'];
            }
        }

        $grounding = is_array($candidate['groundingMetadata'] ?? null) ? $candidate['groundingMetadata'] : [];
        $sources = [];
        foreach (Clean::rows($grounding['groundingChunks'] ?? null) as $chunk) {
            $web = is_array($chunk['web'] ?? null) ? $chunk['web'] : [];
            $uri = $web['uri'] ?? null;
            $domain = Clean::domain($web['title'] ?? null);
            // Google hands out a redirect of its own and puts the real domain into the title.
            if (is_string($uri) && strtolower((string) parse_url($uri, PHP_URL_HOST)) === self::REDIRECT_HOST) {
                $uri = $domain === null ? null : 'https://'.$domain.'/';
            }
            $sources[] = [$uri, $web['title'] ?? null];
        }

        $usage = is_array($answer['usageMetadata'] ?? null) ? $answer['usageMetadata'] : [];
        $sum = static fn (string ...$keys): ?float => array_reduce($keys, static fn (?float $sum, string $key): ?float => $sum === null ? null : $sum + (Clean::number($usage[$key] ?? 0) ?? 0), isset($usage[$keys[0]]) ? 0.0 : null);
        // Billed per query; the answer names the queries, not the bill.
        $searches = is_array($grounding['webSearchQueries'] ?? null) ? count($grounding['webSearchQueries']) : 0;

        return EngineAnswer::make($text, $sources, $model, EngineAnswer::cost(
            $this->account,
            $sum('promptTokenCount', 'toolUsePromptTokenCount'),
            $sum('candidatesTokenCount', 'thoughtsTokenCount'),
            $searches,
        ));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-goog-api-key' => (string) $this->account->secret];
    }
}
