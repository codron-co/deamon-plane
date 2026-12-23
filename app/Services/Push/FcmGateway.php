<?php

namespace App\Services\Push;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Firebase Cloud Messaging, HTTP v1. */
final class FcmGateway
{
    /** Google keeps a message for at most 28 days. */
    private const MAX_TTL = 2_419_200;

    public function __construct(private readonly FcmToken $token) {}

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, PushResult> one result for every token, under its key
     */
    public function send(PushMessage $message, FcmAccount $account, string $package, array $tokens): array
    {
        try {
            $bearer = $this->token->for($account);
        } catch (PushTokenException $exception) {
            return PushResult::all($tokens, $exception->result);
        } catch (Throwable $exception) {
            report($exception);

            return PushResult::all($tokens, new PushResult(PushOutcome::Retry, 'TokenUnavailable'));
        }

        $url = 'https://fcm.googleapis.com/v1/projects/'.$account->projectId.'/messages:send';
        $responses = Http::pool(function (Pool $pool) use ($tokens, $bearer, $url, $message, $package): void {
            foreach ($tokens as $index => $token) {
                $pool->as((string) $index)
                    ->withOptions(['version' => 2.0, 'allow_redirects' => false, 'curl' => [CURLOPT_PIPEWAIT => true]])
                    ->connectTimeout(5)
                    ->timeout(12)
                    ->withToken($bearer)
                    ->withBody(self::payload($message, $package, $token), 'application/json')
                    ->post($url);
            }
        });

        // One accepted message proves that key, project, package and text are right.
        $proven = collect($responses)->contains(fn (mixed $response): bool => $response instanceof Response && $response->status() === 200);
        $results = [];
        foreach ($tokens as $index => $token) {
            $results[$index] = $this->result($responses[(string) $index] ?? null, $proven);
        }

        if (collect($results)->contains(fn (PushResult $result): bool => $result->reason === 'UNAUTHENTICATED')) {
            $this->token->forget($account);
        }

        return $results;
    }

    public static function payload(PushMessage $message, string $package, string $token): string
    {
        return json_encode(['message' => [
            'token' => $token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => ['url' => $message->url, 'nid' => (string) $message->id],
            'android' => [
                'priority' => 'HIGH',
                'ttl' => max(0, min(self::MAX_TTL, $message->expiresAt - now()->getTimestamp())).'s',
                // Google refuses a token of another app.
                'restricted_package_name' => $package,
                // A new notification with the same tag replaces the old one on the screen.
                'notification' => ['sound' => 'default', 'tag' => $message->collapseId],
            ],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function result(mixed $response, bool $proven): PushResult
    {
        if (! $response instanceof Response) {
            return new PushResult(PushOutcome::Retry, 'ConnectionFailed');
        }

        $status = $response->status();
        if ($status === 200) {
            return new PushResult(PushOutcome::Sent);
        }
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];
        $details = array_filter((array) ($error['details'] ?? []), 'is_array');
        // `errorCode` is FCM's own code; `status` is the general Google code (NOT_FOUND, PERMISSION_DENIED ...).
        $fcmCode = collect($details)->first(fn (array $detail): bool => is_string($detail['errorCode'] ?? null))['errorCode'] ?? null;
        $reason = $fcmCode ?? ($error['status'] ?? null);
        $reason = is_string($reason) && preg_match('/^[A-Z_]{1,40}$/D', $reason) === 1 ? $reason : 'Http'.$status;

        return match (true) {
            $reason === 'UNREGISTERED' => new PushResult(PushOutcome::Gone, $reason),
            // The access token was withdrawn early; the next call gets a new one, and a refused key shows there.
            $reason === 'UNAUTHENTICATED' => new PushResult(PushOutcome::Retry, $reason),
            $status === 429, $status >= 500 => new PushResult(PushOutcome::Retry, $reason, retryAfter: ApnsGateway::retryAfter($response, 1)),
            $status === 400 => $this->invalid($error, $details, $reason, $proven),
            // The token was made for another Firebase project: only this device.
            $reason === 'SENDER_ID_MISMATCH' => new PushResult(PushOutcome::Failed, $reason),
            // PERMISSION_DENIED, unknown project. When others got through it is only this device.
            in_array($status, [401, 403, 404], true) => new PushResult($proven ? PushOutcome::Failed : PushOutcome::Misconfigured, $reason),
            default => new PushResult(PushOutcome::Failed, $reason),
        };
    }

    /**
     * INVALID_ARGUMENT means a bad token or a bad request. Google: with a valid payload it is the
     * token. The payload is known to be valid when another device of the same call got it, or when
     * Google names the token as the invalid part. Anything else must not delete a device.
     *
     * @param  array<mixed>  $error
     * @param  array<mixed>  $details
     */
    private function invalid(array $error, array $details, string $reason, bool $proven): PushResult
    {
        $texts = [$error['message'] ?? null];
        foreach ($details as $detail) {
            foreach ((array) ($detail['fieldViolations'] ?? []) as $violation) {
                $texts[] = is_array($violation) && ($violation['field'] ?? null) === 'message.token' ? ($violation['description'] ?? null) : null;
            }
        }
        $text = implode(' ', array_filter($texts, 'is_string'));

        return match (true) {
            $reason !== 'INVALID_ARGUMENT' => new PushResult(PushOutcome::Failed, $reason),
            $proven => new PushResult(PushOutcome::Gone, 'InvalidRegistration'),
            // The token belongs to an app with another package.
            stripos($text, 'package') !== false => new PushResult(PushOutcome::Failed, 'PackageMismatch'),
            preg_match('/not a valid FCM registration token|invalid registration/i', $text) === 1 => new PushResult(PushOutcome::Gone, 'InvalidRegistration'),
            default => new PushResult(PushOutcome::Failed, $reason),
        };
    }
}
