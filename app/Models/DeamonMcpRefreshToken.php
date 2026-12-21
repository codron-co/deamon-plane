<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plane-issued refresh token (SHA-256 only). Rotates on every use; `rotated_to_id` is the successor.
 */
class DeamonMcpRefreshToken extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'token_hash',
        'deamon_mcp_connection_id',
        'deamon_mcp_client_id',
        'scope',
        'expires_at',
        'used_at',
        'revoked_at',
        'rotated_to_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DeamonMcpConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(DeamonMcpConnection::class, 'deamon_mcp_connection_id');
    }
}
