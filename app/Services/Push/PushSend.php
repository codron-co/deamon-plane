<?php

namespace App\Services\Push;

use Throwable;

/** The checked body of a send call. An app id in the body is not even read. */
final class PushSend
{
    public const MAX_DEVICES = 100;

    /** Apple's and Google's limit for the whole payload. */
    private const MAX_PAYLOAD = 4096;

    /** @param  list<string>  $devices */
    private function __construct(
        public readonly string $requestId,
        public readonly string $platform,
        public readonly string $environment,
        public readonly PushMessage $message,
        public readonly array $devices,
    ) {}

    /**
     * The signature does not cover the address, so the body has to name its purpose.
     *
     * @return array<string, mixed>
     *
     * @throws PushException
     */
    public static function body(string $json, string $purpose): array
    {
        try {
            $body = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $body = null;
        }
        if (! is_array($body) || ($body['purpose'] ?? null) !== $purpose) {
            throw self::invalid();
        }

        return $body;
    }

    /** @throws PushException */
    public static function from(string $json): self
    {
        $body = self::body($json, 'push.send');
        $note = $body['notification'] ?? null;
        $devices = $body['devices'] ?? null;
        $platform = $body['platform'] ?? null;
        $environment = $body['environment'] ?? null;

        $valid = is_string($body['request_id'] ?? null)
            && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $body['request_id']) === 1
            && (($platform === 'ios' && in_array($environment, ['production', 'sandbox'], true)) || ($platform === 'android' && $environment === 'production'))
            && is_array($note)
            && preg_match('/^[1-9]\d{0,17}$/D', is_scalar($note['id'] ?? null) ? (string) $note['id'] : '') === 1
            && self::text($note, 'title') && self::text($note, 'body') && self::text($note, 'url')
            && is_int($note['expires_at'] ?? null) && $note['expires_at'] > 0
            && self::text($note, 'collapse_id') && strlen($note['collapse_id']) <= 64 && preg_match('/^[\x21-\x7E]+$/D', $note['collapse_id']) === 1
            && is_array($devices) && array_is_list($devices) && $devices !== [] && count($devices) <= self::MAX_DEVICES
            && array_filter($devices, static fn (mixed $device): bool => ! is_string($device) || $device === '' || strlen($device) > 1024) === [];
        if (! $valid) {
            throw self::invalid();
        }

        $message = new PushMessage((int) $note['id'], $note['title'], $note['body'], $note['url'], $note['expires_at'], $note['collapse_id']);
        if (strlen(ApnsGateway::payload($message)) > self::MAX_PAYLOAD) {
            throw self::invalid();
        }

        return new self(strtolower($body['request_id']), $platform, $environment, $message, $devices);
    }

    /** What the request id is bound to. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([$this->platform, $this->environment, (array) $this->message, $this->devices]));
    }

    /** The token becomes a part of Apple's address: nothing but the expected characters gets there. */
    public function acceptsToken(string $token): bool
    {
        return preg_match($this->platform === 'ios' ? '/^(?:[0-9A-Fa-f]{2}){32,100}$/D' : '/^[A-Za-z0-9_:\-]{32,1024}$/D', $token) === 1;
    }

    /** @param  array<mixed>  $note */
    private static function text(array $note, string $key): bool
    {
        return is_string($note[$key] ?? null) && trim($note[$key]) !== '';
    }

    private static function invalid(): PushException
    {
        return new PushException('invalid', 422);
    }
}
