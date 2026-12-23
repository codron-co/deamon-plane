<?php

namespace App\Services\Push;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Apple Push Notification service (HTTP/2, token based). The request URL carries the device token:
 * the text of a connection error is never logged, only a fixed reason is returned.
 */
final class ApnsGateway
{
    public const HOSTS = [
        'production' => 'https://api.push.apple.com',
        'sandbox' => 'https://api.sandbox.push.apple.com',
    ];

    /** The app id is wrong or closed to this key. Every 403 is a configuration problem anyway. */
    private const CONFIG_REASONS = ['BadTopic', 'MissingTopic', 'TopicDisallowed'];

    public function __construct(private readonly ApnsToken $token) {}

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, PushResult> one result for every token, under its key
     */
    public function send(PushMessage $message, ApnsKey $key, string $bundleId, string $environment, array $tokens): array
    {
        try {
            $jwt = $this->token->for($key);
        } catch (Throwable $exception) {
            // The cache did not answer: no request was made, trying again is safe.
            report($exception);

            return PushResult::all($tokens, new PushResult(PushOutcome::Retry, 'TokenUnavailable'));
        }

        $payload = self::payload($message);
        $responses = Http::pool(function (Pool $pool) use ($tokens, $jwt, $bundleId, $environment, $message, $payload): void {
            foreach ($tokens as $index => $token) {
                $pool->as((string) $index)
                    ->withOptions(['version' => 2.0, 'allow_redirects' => false, 'curl' => [CURLOPT_PIPEWAIT => true]])
                    ->connectTimeout(5)
                    ->timeout(12)
                    ->withHeaders([
                        'authorization' => 'bearer '.$jwt,
                        'apns-topic' => $bundleId,
                        'apns-push-type' => 'alert',
                        'apns-priority' => '10',
                        'apns-expiration' => (string) $message->expiresAt,
                        'apns-collapse-id' => $message->collapseId,
                    ])
                    ->withBody($payload, 'application/json')
                    ->post(self::HOSTS[$environment].'/3/device/'.$token);
            }
        });

        $results = [];
        foreach ($tokens as $index => $token) {
            $results[$index] = $this->result($responses[(string) $index] ?? null);
        }

        if (collect($results)->contains(fn (PushResult $result): bool => $result->reason === 'ExpiredProviderToken')) {
            $this->token->expire($key);
        }

        return $results;
    }

    public static function payload(PushMessage $message): string
    {
        return json_encode([
            'aps' => [
                'alert' => ['title' => $message->title, 'body' => $message->body],
                'sound' => 'default',
            ],
            'url' => $message->url,
            'nid' => $message->id,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Apple accepts no other connection. */
    public static function supportsHttp2(): bool
    {
        $curl = curl_version();

        return is_array($curl) && ($curl['features'] & CURL_VERSION_HTTP2) !== 0;
    }

    private function result(mixed $response): PushResult
    {
        if (! $response instanceof Response) {
            return new PushResult(PushOutcome::Retry, 'ConnectionFailed');
        }

        $status = $response->status();
        if ($status === 200) {
            return new PushResult(PushOutcome::Sent);
        }
        $reason = $response->json('reason');
        $reason = is_string($reason) && preg_match('/^[A-Za-z]{1,40}$/D', $reason) === 1 ? $reason : 'Http'.$status;

        return match (true) {
            $status === 410 => new PushResult(PushOutcome::Gone, $reason, $this->since($response->json('timestamp'))),
            $reason === 'BadDeviceToken' => new PushResult(PushOutcome::Gone, $reason),
            $reason === 'ExpiredProviderToken', $status === 429 => new PushResult(PushOutcome::Retry, $reason, retryAfter: self::retryAfter($response, 1)),
            // Apple asks for at least 15 minutes after a 5xx.
            $status >= 500 => new PushResult(PushOutcome::Retry, $reason, retryAfter: self::retryAfter($response, 15)),
            $status === 403, in_array($reason, self::CONFIG_REASONS, true) => new PushResult(PushOutcome::Misconfigured, $reason),
            default => new PushResult(PushOutcome::Failed, $reason),
        };
    }

    private function since(mixed $milliseconds): ?Carbon
    {
        return is_numeric($milliseconds) && $milliseconds > 0 ? Carbon::createFromTimestampMs((int) $milliseconds) : null;
    }

    /** Minutes: what the answer asks for (at most an hour), but never less than the minimum. */
    public static function retryAfter(Response $response, int $minimum): int
    {
        $seconds = $response->header('Retry-After');

        return max($minimum, ctype_digit($seconds) ? min(60, (int) ceil((int) $seconds / 60)) : 0);
    }
}
