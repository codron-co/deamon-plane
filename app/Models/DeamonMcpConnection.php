<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One customer site linked to one ChatGPT authorization. The site's tokens are encrypted at
 * rest and never logged; Plane's access token is stored as its SHA-256 only.
 */
class DeamonMcpConnection extends Model
{
    use HasUlids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    /** The site refused the token and the refresh failed: the customer has to connect again. */
    public const STATUS_BROKEN = 'broken';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'site_id',
        'deamon_mcp_client_id',
        'status',
        'site_origin',
        'site_access_token',
        'site_refresh_token',
        'site_token_expires_at',
        'site_scope',
        'access_token_hash',
        'access_expires_at',
        'scope',
        'last_used_at',
        'last_used_ip',
        'revoked_at',
        'status_reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'site_access_token',
        'site_refresh_token',
        'access_token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'site_access_token' => 'encrypted',
            'site_refresh_token' => 'encrypted',
            'site_token_expires_at' => 'datetime',
            'access_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<DeamonMcpClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(DeamonMcpClient::class, 'deamon_mcp_client_id');
    }

    /**
     * @return HasMany<DeamonMcpRefreshToken, $this>
     */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(DeamonMcpRefreshToken::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
