<?php

namespace App\Services\BotShield;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Outcome of one bot shield call to a CMS. `state` is the allowlisted `bot_shield`
 * body; anything else the CMS sends is dropped. An older CMS without the endpoint
 * is `cms_too_old`: reported, but not a failure.
 */
final class BotShieldResult
{
    public const UNSUPPORTED = 'cms_too_old';

    /** Another push for the same site is running; nothing was sent or recorded. */
    public const BUSY = 'push_in_progress';

    /** Log decisions that kept a request away from the site. */
    public const STOPPED = ['challenge', 'visitor_limit', 'bot_limit', 'bot_block', 'bot_fake'];

    /** Observe mode: what would have been stopped. */
    public const WOULD_STOP = ['would_challenge', 'would_block'];

    /**
     * @param  array<string, mixed>|null  $state
     */
    private function __construct(
        public readonly bool $ok,
        public readonly ?array $state = null,
        public readonly ?string $error = null,
    ) {}

    /**
     * @param  array<string, mixed>  $body  the CMS `bot_shield` object
     */
    public static function success(array $body): self
    {
        return new self(true, self::allowlist($body));
    }

    public static function failure(string $error): self
    {
        return new self(false, null, Str::limit($error, 250, '…'));
    }

    public function unsupported(): bool
    {
        return $this->error === self::UNSUPPORTED;
    }

    /** Neither done nor "this CMS has no such endpoint". */
    public function failed(): bool
    {
        return ! $this->ok && ! $this->unsupported();
    }

    public function message(): string
    {
        return $this->error === null ? '' : self::errorLabel($this->error);
    }

    public static function errorLabel(string $error): string
    {
        $key = 'bot_shield.errors.'.Str::before($error, ':');

        return Lang::has($key) ? (string) __($key) : (string) __('bot_shield.errors.other', ['error' => $error]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function allowlist(array $body): array
    {
        $limits = is_array($body['limits'] ?? null) ? $body['limits'] : [];
        $decisions = [];
        foreach (is_array($body['last_24h'] ?? null) ? $body['last_24h'] : [] as $decision => $count) {
            if (is_string($decision) && preg_match('/^[a-z0-9_]{1,32}$/', $decision) === 1 && is_int($count) && $count >= 0) {
                $decisions[$decision] = $count;
            }
        }

        return [
            'enabled' => ($body['enabled'] ?? false) === true,
            'mode' => self::mode($body['mode'] ?? null),
            'plane_mode' => self::mode($body['plane_mode'] ?? null),
            'effective_mode' => self::mode($body['effective_mode'] ?? null),
            'level' => ($body['level'] ?? null) === 'high' ? 'high' : 'normal',
            'level_until' => self::str($body['level_until'] ?? null),
            'applied_at' => self::str($body['applied_at'] ?? null),
            'apply_error' => self::str($body['apply_error'] ?? null),
            'ranges_updated_at' => self::str($body['ranges_updated_at'] ?? null),
            'keys_active' => is_int($body['keys_active'] ?? null) ? $body['keys_active'] : 0,
            'limits' => [
                'crawler_keys' => is_int($limits['crawler_keys'] ?? null) ? $limits['crawler_keys'] : null,
                'crawler_rpm' => is_int($limits['crawler_rpm'] ?? null) ? $limits['crawler_rpm'] : null,
                'crawler_daily' => is_int($limits['crawler_daily'] ?? null) ? $limits['crawler_daily'] : null,
            ],
            'last_24h' => $decisions,
            'stopped_24h' => array_sum(array_intersect_key($decisions, array_flip(self::STOPPED))),
            'would_stop_24h' => array_sum(array_intersect_key($decisions, array_flip(self::WOULD_STOP))),
        ];
    }

    private static function mode(mixed $value): ?string
    {
        return in_array($value, ['off', 'observe', 'enforce'], true) ? $value : null;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), 300, '…') : null;
    }
}
