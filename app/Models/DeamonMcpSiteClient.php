<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plane's client registration at one site's OAuth server, and the site's MCP origin as
 * verified from its protected resource document (always one of the site's own hosts).
 */
class DeamonMcpSiteClient extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'site_id',
        'base_url',
        'resource',
        'client_id',
        'registered_at',
        'last_token_at',
        'checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'registered_at' => 'datetime',
            'last_token_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
