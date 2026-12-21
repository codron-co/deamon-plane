<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An MCP client (ChatGPT) registered at Plane over dynamic client registration. Public client:
 * no secret, PKCE binds the authorization code.
 */
class DeamonMcpClient extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'name',
        'redirect_uris',
        'registered_ip',
        'registered_net',
        'redirect_kind',
        'last_used_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function allowsRedirectUri(string $uri): bool
    {
        foreach ((array) $this->redirect_uris as $registered) {
            if (is_string($registered) && hash_equals($registered, $uri)) {
                return true;
            }
        }

        return false;
    }
}
