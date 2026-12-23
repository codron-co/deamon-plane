<?php

namespace App\Services\Push;

use OpenSSLAsymmetricKey;
use SensitiveParameter;

/** An Apple push key that is known to work with ES256. */
final class ApnsKey
{
    private function __construct(
        public readonly string $keyId,
        public readonly string $teamId,
        #[SensitiveParameter]
        private readonly string $pem,
    ) {}

    public static function from(string $keyId, string $teamId, #[SensitiveParameter] string $pem): ?self
    {
        foreach ([$keyId, $teamId] as $id) {
            if (preg_match('/^[A-Z0-9]{10}$/D', $id) !== 1) {
                return null;
            }
        }

        return self::parse($pem) === null ? null : new self($keyId, $teamId, $pem);
    }

    public function privateKey(): OpenSSLAsymmetricKey
    {
        return self::parse($this->pem) ?? throw new \RuntimeException('APNs private key is not usable.');
    }

    /** For the cache key: a changed key never uses the old token. */
    public function fingerprint(): string
    {
        return hash('sha256', $this->keyId.'|'.$this->teamId.'|'.$this->pem);
    }

    /** ES256 only works with the P-256 curve. */
    public static function parse(#[SensitiveParameter] string $pem): ?OpenSSLAsymmetricKey
    {
        $key = str_contains($pem, 'PRIVATE KEY-----') ? @openssl_pkey_get_private($pem) : false;
        if ($key === false) {
            // Keeps the error queue out of the message of another openssl call.
            while (openssl_error_string() !== false) {
            }

            return null;
        }
        $details = openssl_pkey_get_details($key);

        return is_array($details) && ($details['ec']['curve_name'] ?? null) === 'prime256v1' ? $key : null;
    }
}
