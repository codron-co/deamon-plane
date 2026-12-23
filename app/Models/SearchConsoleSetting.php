<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Plane's one Google Search Console connection. The client secret and both tokens stay
 * here, encrypted; customer sites only get their own search data
 * (docs/modules/search-console.md).
 */
class SearchConsoleSetting extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = ['client_id', 'client_secret'];

    /**
     * @var list<string>
     */
    protected $hidden = ['client_secret', 'refresh_token', 'access_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'broken_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return static::query()->oldest('id')->first() ?? new self;
    }

    public function hasClientSecret(): bool
    {
        return filled($this->attributes['client_secret'] ?? null);
    }

    /** Client id and secret are stored, so "connect with Google" can start. */
    public function isConfigured(): bool
    {
        return filled($this->client_id) && $this->hasClientSecret();
    }

    public function hasConnection(): bool
    {
        return filled($this->attributes['refresh_token'] ?? null);
    }

    /** Stored and not refused by Google. */
    public function isConnected(): bool
    {
        return $this->isConfigured() && $this->hasConnection() && $this->broken_at === null;
    }

    /** missing | ready | connected | broken */
    public function state(): string
    {
        return match (true) {
            ! $this->isConfigured() => 'missing',
            ! $this->hasConnection() => 'ready',
            $this->broken_at !== null => 'broken',
            default => 'connected',
        };
    }

    /** Forgets the Google account; the client id and secret stay. Not saved here. */
    public function clearConnection(): void
    {
        $this->forceFill([
            'refresh_token' => null,
            'access_token' => null,
            'access_token_expires_at' => null,
            'account_email' => null,
            'connected_at' => null,
            'broken_at' => null,
            'last_error' => null,
            'last_error_at' => null,
        ]);
    }

    /**
     * For audit rows: facts, never a secret or token.
     *
     * @return array{client_id: string|null, has_client_secret: bool, connected: bool, account_email: string|null}
     */
    public function auditSnapshot(): array
    {
        return [
            'client_id' => $this->client_id,
            'has_client_secret' => $this->hasClientSecret(),
            'connected' => $this->isConnected(),
            'account_email' => $this->account_email,
        ];
    }
}
