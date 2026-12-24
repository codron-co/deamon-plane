<?php

namespace App\Services\SeoPro\Providers;

use App\Services\SeoPro\ProviderException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** One plain HTTPS call to a provider: no redirect, bounded time and size, Plane's own error codes. */
final class ProviderHttp
{
    /** With the host proof before it (8 s at most) a call ends well below the site's 90 seconds. */
    public const TIMEOUT = 70;

    public const CHECK_TIMEOUT = 15;

    /** Words of OpenAI and Anthropic for an empty account or a spend limit of their own. */
    private const NO_BALANCE = [
        'insufficient_quota', 'billing_error', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded',
        'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded', 'enforced_spend_limit_reached',
    ];

    /**
     * @param  array<string, string>  $headers
     * @param  array<mixed>|null  $body  JSON body; null sends a GET
     * @return array<mixed>
     *
     * @throws ProviderException
     */
    public static function send(string $url, #[\SensitiveParameter] array $headers, ?array $body = null, int $timeout = self::TIMEOUT, int $maxBytes = 5_000_000): array
    {
        $response = self::attempt($url, $headers, $body, $timeout, $maxBytes);
        $json = json_decode($response->body(), true, 256);
        $json = is_array($json) ? $json : null;

        if (! $response->successful()) {
            throw new ProviderException(self::problem($response->status(), $json));
        }

        // Answered but unreadable: it was probably charged.
        return $json ?? throw new ProviderException('invalid_response', null);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<mixed>|null  $body
     */
    private static function attempt(string $url, #[\SensitiveParameter] array $headers, ?array $body, int $timeout, int $maxBytes): Response
    {
        $tooLarge = false;
        try {
            $request = Http::withHeaders($headers)->acceptJson()->asJson()
                ->timeout($timeout)->connectTimeout(5)
                ->withUserAgent('Deamon-Plane/1')
                ->withOptions([
                    'allow_redirects' => false,
                    'progress' => static function (int $size, int $loaded) use ($maxBytes, &$tooLarge): void {
                        if ($size > $maxBytes || $loaded > $maxBytes) {
                            $tooLarge = true;

                            throw new ProviderException('too_large', null);
                        }
                    },
                ]);
            $response = $body === null ? $request->get($url) : $request->post($url, $body);
        } catch (ConnectionException|TransferException $exception) {
            if ($tooLarge) {
                throw new ProviderException('too_large', null);
            }
            // Never reached: nothing to pay. Sent but not answered in time: nobody knows.
            $never = preg_match('/cURL error (?:5|6|7|35|60):/', $exception->getMessage()) === 1;

            throw new ProviderException($never ? 'unreachable' : 'timeout', $never ? 0.0 : null);
        }
        if (strlen($response->body()) > $maxBytes) {
            throw new ProviderException('too_large', null);
        }

        return $response;
    }

    /** @param  array<mixed>|null  $json */
    private static function problem(int $status, ?array $json): string
    {
        // Most providers name the reason; only known words are used, the text never is.
        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];
        $words = array_filter([
            $error['code'] ?? null, $error['type'] ?? null, $error['status'] ?? null, $details['error_code'] ?? null,
            ...array_column(array_filter($details, is_array(...)), 'reason'),
        ], is_string(...));

        return match (true) {
            array_intersect($words, self::NO_BALANCE) !== [], $status === 402 => 'no_balance',
            array_intersect($words, ['API_KEY_INVALID', 'invalid_api_key', 'authentication_error']) !== [], $status === 401 => 'key_refused',
            $status === 403 => 'no_permission',
            $status === 404 => 'not_found',
            $status === 429 => 'quota',
            default => 'http_'.$status,
        };
    }
}
