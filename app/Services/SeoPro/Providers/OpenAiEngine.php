<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;

/** OpenAI Responses API with the web_search tool. */
final class OpenAiEngine implements AnswerEngine
{
    private const API = 'https://api.openai.com/v1/';

    public function __construct(private readonly SeoProProvider $account) {}

    public function check(): void
    {
        ProviderHttp::send(self::API.'models/'.rawurlencode($this->account->modelName()), $this->headers(), timeout: ProviderHttp::CHECK_TIMEOUT);
    }

    public function ask(string $question): Measured
    {
        $model = $this->account->modelName();
        $answer = ProviderHttp::send(self::API.'responses', $this->headers(), [
            'model' => $model,
            'instructions' => EngineAnswer::INSTRUCTION,
            'input' => $question,
            'store' => false,
            'max_output_tokens' => EngineAnswer::MAX_TOKENS,
            // chat-latest does not document it.
            ...(str_starts_with($model, 'chat-') ? [] : ['reasoning' => ['effort' => 'low']]),
            'tools' => [[
                'type' => 'web_search',
                'search_context_size' => 'low',
                'user_location' => ['type' => 'approximate', 'country' => 'TR', 'timezone' => 'Europe/Istanbul'],
            ]],
            'tool_choice' => 'required',
            'max_tool_calls' => EngineAnswer::MAX_SEARCHES,
        ]);

        $text = '';
        $sources = [];
        $searches = 0;
        foreach (Clean::rows($answer['output'] ?? null) as $item) {
            if (($item['type'] ?? null) === 'web_search_call') {
                $searches++;
            }
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach (Clean::rows($item['content'] ?? null) as $part) {
                if (($part['type'] ?? null) !== 'output_text' || ! is_string($part['text'] ?? null)) {
                    continue;
                }
                $text .= $part['text'];
                foreach (Clean::rows($part['annotations'] ?? null) as $note) {
                    if (($note['type'] ?? null) === 'url_citation') {
                        $sources[] = [$note['url'] ?? null, $note['title'] ?? null];
                    }
                }
            }
        }

        return EngineAnswer::make($text, $sources, $model, EngineAnswer::cost($this->account, $answer['usage']['input_tokens'] ?? null, $answer['usage']['output_tokens'] ?? null, $searches));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->account->secret];
    }
}
