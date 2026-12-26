<?php

namespace App\Services\SiteAssistant\Worker;

use App\Services\SiteAssistant\BoundedHttp;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use stdClass;

/**
 * Anthropic Messages API, one call without streaming. Whether it may be made and paid for is decided before
 * (AssistantWorker, AssistantLedger). The key is read here from the server's environment and goes into the
 * request header only.
 */
final class ModelClient
{
    private const URL = 'https://api.anthropic.com/v1/messages';

    private const VERSION = '2026-10-21';

    private const MAX_BYTES = 5_000_000;

    /** Words for an empty account or a spend limit set at the provider; they also come as a 429. */
    private const NO_BALANCE = [
        'billing_error', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'api_key_spend_limit_exceeded',
        'organization_usage_limit_exceeded', 'workspace_spend_limit_exceeded', 'enforced_spend_limit_reached',
    ];

    /**
     * A spend limit the owner set in the provider's console comes as a plain 400; only its words tell it apart
     * (https://platform.claude.com/docs/en/api/rate-limits, "Setting your own spend limit", read 26.12.2026).
     */
    private const OWN_LIMIT = '/\AYou have reached your specified (?:workspace )?API usage limits/';

    public static function hasKey(): bool
    {
        return self::key() !== null;
    }

    /**
     * The request as it is sent; its length is also the upper bound of its tokens. Tools and instructions are
     * the same bytes in every call and come first, so they are read from the cache.
     *
     * @param  list<array<string, mixed>>  $tools
     * @param  list<array<string, mixed>>  $messages
     */
    public static function body(string $model, string $instructions, array $tools, array $messages, int $maxTokens): string
    {
        return self::json([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'output_config' => ['effort' => AssistantModels::effort($model)],
            // Moves along with the conversation; the mark on the instructions holds the shared part.
            'cache_control' => ['type' => 'ephemeral'],
            'tools' => $tools,
            'system' => [['type' => 'text', 'text' => $instructions, 'cache_control' => ['type' => 'ephemeral']]],
            'messages' => $messages,
        ]);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @throws ModelFailure */
    public function send(string $body, int $timeout): ModelAnswer
    {
        $key = self::key() ?? throw new ModelFailure('no_key', ModelFailure::ACCOUNT, false);
        $response = $this->post($key, $body, $timeout);
        $json = json_decode(BoundedHttp::body($response), false, 256);

        if (! $response->successful()) {
            throw self::failure($response, $json);
        }
        if (! $json instanceof stdClass || ! is_string($json->stop_reason ?? null) || ! is_array($json->content ?? null)) {
            throw new ModelFailure('invalid_answer', ModelFailure::PASSING, true);
        }

        return new ModelAnswer(
            $json->stop_reason,
            array_values(array_filter($json->content, static fn (mixed $block): bool => $block instanceof stdClass)),
            ModelUsage::from($json->usage ?? null),
        );
    }

    /** @throws ModelFailure */
    private function post(#[\SensitiveParameter] string $key, string $body, int $timeout): Response
    {
        try {
            $response = BoundedHttp::limit(Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => self::VERSION]), self::MAX_BYTES)
                ->acceptJson()
                ->withUserAgent('Deamon-Plane/1')
                ->connectTimeout(5)->timeout(max(1, $timeout))
                ->withoutRedirecting()
                ->withBody($body, 'application/json')
                ->post(self::URL);
        } catch (ConnectionException|TransferException|RuntimeException $exception) {
            // Never connected: nothing to pay. Sent but not answered: nobody knows. The cause is not passed on.
            $never = preg_match('/cURL error (?:5|6|7|35|60):/', $exception->getMessage()) === 1;

            throw new ModelFailure($never ? 'unreachable' : 'timeout', ModelFailure::PASSING, ! $never);
        }

        return $response;
    }

    private static function failure(Response $response, mixed $json): ModelFailure
    {
        $status = $response->status();
        $words = array_filter([$json->error->type ?? null, $json->error->details->error_code ?? null], is_string(...));
        // Read here only; the provider's text is not passed on.
        $message = is_string($json->error->message ?? null) ? $json->error->message : '';
        $wait = $response->header('Retry-After');
        $retryAfter = ctype_digit($wait) ? (int) $wait : null;

        return match (true) {
            $status === 402, array_intersect($words, self::NO_BALANCE) !== [], $status === 400 && preg_match(self::OWN_LIMIT, $message) === 1 => new ModelFailure('no_balance', ModelFailure::ACCOUNT, false),
            $status === 401 => new ModelFailure('key_refused', ModelFailure::ACCOUNT, false),
            $status === 403 => new ModelFailure('no_access', ModelFailure::ACCOUNT, false),
            $status === 404 => new ModelFailure('model_not_found', ModelFailure::ACCOUNT, false),
            $status === 429 => new ModelFailure('rate_limited', ModelFailure::PASSING, false, $retryAfter),
            $status === 529 => new ModelFailure('overloaded', ModelFailure::PASSING, false, $retryAfter),
            // The work may have been done before it broke.
            $status >= 500 => new ModelFailure('http_'.$status, ModelFailure::PASSING, true, $retryAfter),
            default => new ModelFailure('http_'.$status, ModelFailure::REQUEST, false),
        };
    }

    private static function key(): ?string
    {
        $key = config('site_assistant.api_key');
        $key = is_string($key) ? trim($key) : '';

        return preg_match('/\A[\x21-\x7E]{8,512}\z/', $key) === 1 ? $key : null;
    }
}
