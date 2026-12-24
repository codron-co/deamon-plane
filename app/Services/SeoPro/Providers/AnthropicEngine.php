<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;

/** Anthropic Messages API with the web search server tool. */
final class AnthropicEngine implements AnswerEngine
{
    private const API = 'https://api.anthropic.com/v1/';

    public function __construct(private readonly SeoProProvider $account) {}

    public function check(): void
    {
        ProviderHttp::send(self::API.'models/'.rawurlencode($this->account->modelName()), $this->headers(), timeout: ProviderHttp::CHECK_TIMEOUT);
    }

    public function ask(string $question): Measured
    {
        $started = hrtime(true);
        try {
            $answer = $this->message($question, ['country' => 'TR'], ProviderHttp::TIMEOUT);
        } catch (ProviderException $exception) {
            // The docs name no list of countries, and one that is not supported is a plain 400.
            if ($exception->error !== 'http_400') {
                throw $exception;
            }
            // Both calls share the time of one.
            $left = ProviderHttp::TIMEOUT - (int) ceil((hrtime(true) - $started) / 1e9);
            $answer = $left > 5 ? $this->message($question, [], $left) : throw $exception;
        }

        // Text before the last search is only "let me look that up".
        $text = '';
        $sources = [];
        foreach (Clean::rows($answer['content'] ?? null) as $block) {
            if (($block['type'] ?? null) === 'web_search_tool_result') {
                $text = '';
                $sources = [];
            }
            if (($block['type'] ?? null) !== 'text' || ! is_string($block['text'] ?? null)) {
                continue;
            }
            $text .= $block['text'];
            foreach (Clean::rows($block['citations'] ?? null) as $citation) {
                if (($citation['type'] ?? null) === 'web_search_result_location') {
                    $sources[] = [$citation['url'] ?? null, $citation['title'] ?? null];
                }
            }
        }

        $usage = is_array($answer['usage'] ?? null) ? $answer['usage'] : [];

        return EngineAnswer::make($text, $sources, $this->account->modelName(), EngineAnswer::cost(
            $this->account,
            $usage['input_tokens'] ?? null,
            $usage['output_tokens'] ?? null,
            Clean::whole($usage['server_tool_use']['web_search_requests'] ?? null, 100) ?? 0,
        ));
    }

    /**
     * @param  array<string, string>  $country
     * @return array<mixed>
     */
    private function message(string $question, array $country, int $timeout): array
    {
        return ProviderHttp::send(self::API.'messages', $this->headers(), [
            'model' => $this->account->modelName(),
            'max_tokens' => EngineAnswer::MAX_TOKENS,
            // Haiku 5.5 can switch thinking off; the newer models refuse that with a 400.
            ...($this->account->modelName() === 'claude-haiku-5-5' ? ['thinking' => ['type' => 'disabled']] : []),
            'output_config' => ['effort' => 'low'],
            'system' => EngineAnswer::INSTRUCTION,
            'tools' => [[
                // The later versions bring code execution along.
                'type' => 'web_search_20250305',
                'name' => 'web_search',
                'max_uses' => EngineAnswer::MAX_SEARCHES,
                'user_location' => ['type' => 'approximate', 'timezone' => 'Europe/Istanbul'] + $country,
            ]],
            'messages' => [['role' => 'user', 'content' => $question]],
        ], $timeout);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-api-key' => (string) $this->account->secret, 'anthropic-version' => '2023-06-01'];
    }
}
