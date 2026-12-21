<?php

namespace App\Models;

use App\Support\PublicAppUrl;
use Illuminate\Database\Eloquent\Model;

/**
 * Deamon MCP gateway settings (one row): the public base URL every advertised OAuth/MCP URL is
 * built from (default: Plane's own URL) and the OpenAI apps domain verification token.
 */
class DeamonMcpSetting extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'public_base_url',
        'openai_challenge_tokens',
        'extra_redirect_uris',
    ];

    /** This product's path under the shared MCP host (https://mcp.codron.co/deamon). Routes live here. */
    public const PATH = '/deamon';

    /** Key of the OpenAI domain verification token this Plane serves. */
    public const CHALLENGE_KEY = 'deamon';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['openai_challenge_tokens' => 'array', 'extra_redirect_uris' => 'array'];
    }

    /**
     * @return array<string, string>
     */
    public function challengeTokens(): array
    {
        $tokens = [];
        foreach ((array) $this->openai_challenge_tokens as $key => $token) {
            if (is_string($key) && is_string($token) && $token !== '') {
                $tokens[$key] = $token;
            }
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    public function extraRedirectUris(): array
    {
        return array_values(array_filter((array) $this->extra_redirect_uris, 'is_string'));
    }

    public function servedChallengeToken(): ?string
    {
        return $this->challengeTokens()[self::CHALLENGE_KEY] ?? null;
    }

    public static function current(): self
    {
        return static::query()->where('singleton', 1)->first() ?? new self(['singleton' => 1]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function put(array $values): self
    {
        $row = static::query()->firstOrNew(['singleton' => 1]);
        $row->forceFill(['singleton' => 1] + $values)->save();

        return $row;
    }

    /** Issuer / base of every advertised URL, e.g. https://mcp.codron.co/deamon (no trailing slash). */
    public static function baseUrl(): string
    {
        $configured = trim((string) static::current()->public_base_url);

        return $configured !== '' ? rtrim($configured, '/') : rtrim(PublicAppUrl::forAgents(), '/').self::PATH;
    }

    /** "https://mcp.codron.co/deamon" → "/deamon". */
    public static function basePath(): string
    {
        return rtrim((string) parse_url(self::baseUrl(), PHP_URL_PATH), '/');
    }

    /** "https://mcp.codron.co/deamon" → "https://mcp.codron.co". */
    public static function origin(): string
    {
        $base = self::baseUrl();
        $path = self::basePath();

        return $path !== '' ? substr($base, 0, -strlen($path)) : $base;
    }

    /**
     * An https origin (http only for local development hosts) whose path is this product's
     * route prefix; a bare origin gets the prefix appended. Null when unusable.
     */
    public static function normalizeBaseUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path !== '' && $path !== self::PATH) {
            return null;
        }

        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return null;
        }

        $local = in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.test');
        if ($scheme !== 'https' && ! ($scheme === 'http' && $local)) {
            return null;
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').self::PATH;
    }
}
