<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * APNs provider token (ES256 JWT). Apple refuses one older than 60 minutes and one renewed more often
 * than every 20: it is used for 45 minutes and shared by every process. Encrypted in the cache.
 */
final class ApnsToken
{
    private const USE_SECONDS = 45 * 60;

    private const MIN_REFRESH_SECONDS = 20 * 60;

    public function for(ApnsKey $credentials): string
    {
        return $this->cached($credentials)['jwt'] ?? Cache::lock($this->key($credentials).':lock', 10)->block(
            5,
            fn (): string => $this->cached($credentials)['jwt'] ?? $this->issue($credentials),
        );
    }

    /** Apple called the token stale: the next call makes a new one, but never within 20 minutes. */
    public function expire(ApnsKey $credentials): void
    {
        $current = $this->cached($credentials);
        if ($current !== null && now()->getTimestamp() - $current['iat'] >= self::MIN_REFRESH_SECONDS) {
            Cache::forget($this->key($credentials));
        }
    }

    private function issue(ApnsKey $credentials): string
    {
        $issuedAt = now()->getTimestamp();
        $input = $this->encode((string) json_encode(['alg' => 'ES256', 'kid' => $credentials->keyId]))
            .'.'.$this->encode((string) json_encode(['iss' => $credentials->teamId, 'iat' => $issuedAt]));

        if (! openssl_sign($input, $der, $credentials->privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('APNs token could not be signed.');
        }
        $jwt = $input.'.'.$this->encode($this->rawSignature($der));

        Cache::put($this->key($credentials), Crypt::encrypt(['jwt' => $jwt, 'iat' => $issuedAt]), self::USE_SECONDS);

        return $jwt;
    }

    /** @return array{jwt: string, iat: int}|null */
    private function cached(ApnsKey $credentials): ?array
    {
        $stored = Cache::get($this->key($credentials));
        if (! is_string($stored)) {
            return null;
        }
        try {
            $value = Crypt::decrypt($stored);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) && isset($value['jwt'], $value['iat']) && now()->getTimestamp() - $value['iat'] < self::USE_SECONDS
            ? $value
            : null;
    }

    /** OpenSSL signs in ASN.1 DER; a JWT wants the two 32 byte numbers (r, s) side by side. */
    private function rawSignature(string $der): string
    {
        $offset = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $raw .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $raw;
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function key(ApnsKey $credentials): string
    {
        return 'push:apns:'.$credentials->fingerprint();
    }
}
