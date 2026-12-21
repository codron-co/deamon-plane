<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ChatGPT authorization request while the customer names and approves their site, and the
 * single-use Plane authorization code it ends in. The PKCE verifier for the site is encrypted.
 */
class DeamonMcpAuthorization extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'deamon_mcp_client_id',
        'redirect_uri',
        'client_state',
        'code_challenge',
        'scope',
        'resource',
        'session_hash',
        'site_id',
        'site_state_hash',
        'site_code_verifier',
        'code_hash',
        'code_expires_at',
        'code_used_at',
        'deamon_mcp_connection_id',
        'expires_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'site_code_verifier',
        'code_hash',
        'site_state_hash',
        'session_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'site_code_verifier' => 'encrypted',
            'code_expires_at' => 'datetime',
            'code_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DeamonMcpClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(DeamonMcpClient::class, 'deamon_mcp_client_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<DeamonMcpConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(DeamonMcpConnection::class, 'deamon_mcp_connection_id');
    }
}
