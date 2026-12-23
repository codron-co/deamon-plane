<?php

namespace App\Services\Push;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * OAuth access token of a service account (signed JWT → token), good for about an hour. Encrypted
 * in the cache and shared by every process.
 */
final class FcmToken
{
    public const ENDPOINT = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @throws PushTokenException */
    public function for(FcmAccount $account): string
    {
        try {
            return $this->cached($account) ?? Cache::lock($this->key($account).':lock', 15)->block(
                5,
                fn (): string => $this->cached($account) ?? $this->issue($account),
            );
        } catch (LockTimeoutException) {
            throw new PushTokenException(new PushResult(PushOutcome::Retry, 'TokenUnavailable'));
        }
    }

    public function forget(FcmAccount $account): void
    {
        Cache::forget($this->key($account));
    }

    private function issue(FcmAccount $account): string
    {
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)->post(self::ENDPOINT, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion($account),
            ]);
        } catch (ConnectionException) {
            throw new PushTokenException(new PushResult(PushOutcome::Retry, 'TokenUnavailable'));
        }

        $token = $response->json('access_token');
        if ($response->successful() && is_string($token) && $token !== '') {
            $seconds = (int) $response->json('expires_in', 3600) - 300;
            if ($seconds > 0) {
                Cache::put($this->key($account), Crypt::encryptString($token), min(3300, $seconds));
            }

            return $token;
        }
        if ($response->successful() || $response->status() === 429 || $response->serverError()) {
            throw new PushTokenException(new PushResult(PushOutcome::Retry, 'TokenUnavailable', retryAfter: ApnsGateway::retryAfter($response, 1)));
        }

        // invalid_grant, invalid_client, disabled_client ...: the account or its key is refused.
        $error = $response->json('error');
        $reason = is_string($error) && preg_match('/^[a-z_]{1,40}$/D', $error) === 1 ? Str::studly($error) : 'Http'.$response->status();

        throw new PushTokenException(new PushResult(PushOutcome::Misconfigured, $reason));
    }

    private function assertion(FcmAccount $account): string
    {
        $issuedAt = now()->getTimestamp();
        $input = $this->encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $account->keyId]))
            .'.'.$this->encode((string) json_encode([
                'iss' => $account->clientEmail,
                'scope' => self::SCOPE,
                'aud' => self::ENDPOINT,
                'iat' => $issuedAt,
                'exp' => $issuedAt + 3600,
            ], JSON_UNESCAPED_SLASHES));

        if (! openssl_sign($input, $signature, $account->privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('FCM assertion could not be signed.');
        }

        return $input.'.'.$this->encode($signature);
    }

    /** @phpstan-impure another process may have filled the cache */
    private function cached(FcmAccount $account): ?string
    {
        $stored = Cache::get($this->key($account));
        if (! is_string($stored)) {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return null;
        }
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function key(FcmAccount $account): string
    {
        return 'push:fcm:'.$account->fingerprint();
    }
}
