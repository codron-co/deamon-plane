<?php

namespace App\Services\Push;

use OpenSSLAsymmetricKey;
use SensitiveParameter;

/** A Google service account that may send through FCM HTTP v1. */
final class FcmAccount
{
    private function __construct(
        public readonly string $projectId,
        public readonly string $clientEmail,
        public readonly string $keyId,
        #[SensitiveParameter]
        private readonly string $pem,
    ) {}

    /**
     * The fields of the downloaded JSON file. Its `token_uri` is ignored: Plane only talks to Google.
     *
     * @param  array<string, mixed>  $json
     */
    public static function from(#[SensitiveParameter] array $json): ?self
    {
        $patterns = [
            'type' => '/^service_account$/D',
            'project_id' => '/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D',
            'client_email' => '/^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.gserviceaccount\.com$/D',
            'private_key_id' => '/^[A-Za-z0-9]{8,128}$/D',
        ];
        foreach ($patterns as $field => $pattern) {
            if (! is_string($json[$field] ?? null) || preg_match($pattern, $json[$field]) !== 1) {
                return null;
            }
        }
        $pem = $json['private_key'] ?? null;
        if (! is_string($pem) || self::parse($pem) === null) {
            return null;
        }

        return new self($json['project_id'], $json['client_email'], $json['private_key_id'], $pem);
    }

    /** @return array{type: string, project_id: string, client_email: string, private_key_id: string, private_key: string} only what sending needs */
    public function toSecret(): array
    {
        return [
            'type' => 'service_account',
            'project_id' => $this->projectId,
            'client_email' => $this->clientEmail,
            'private_key_id' => $this->keyId,
            'private_key' => $this->pem,
        ];
    }

    public function privateKey(): OpenSSLAsymmetricKey
    {
        return self::parse($this->pem) ?? throw new \RuntimeException('FCM private key is not usable.');
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->clientEmail.'|'.$this->keyId.'|'.$this->pem);
    }

    private static function parse(#[SensitiveParameter] string $pem): ?OpenSSLAsymmetricKey
    {
        $key = str_contains($pem, 'PRIVATE KEY-----') ? @openssl_pkey_get_private($pem) : false;
        if ($key === false) {
            while (openssl_error_string() !== false) {
            }

            return null;
        }
        $details = openssl_pkey_get_details($key);

        return is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048 ? $key : null;
    }
}
