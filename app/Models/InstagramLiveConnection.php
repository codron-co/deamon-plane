<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Instagram account of a site whose live videos Plane may read, one row a site. The row also holds
 * the Super Admin's permission, so it can exist without a connection.
 */
class InstagramLiveConnection extends Model
{
    use HasUlids;

    public const NONE = 'none';

    public const CONNECTED = 'connected';

    /** Meta refuses the login; only a new one helps. */
    public const LOST = 'lost';

    /** Everything that came from Meta. */
    private const EMPTY = [
        'page_id' => null, 'ig_user_id' => null, 'username' => null, 'fb_user_id' => null, 'access_token' => null,
        'token_expires_at' => null, 'connected_at' => null, 'lost_at' => null, 'lost_reason' => null,
    ];

    /** @var list<string> */
    protected $fillable = ['site_id'];

    /** @var list<string> */
    protected $hidden = ['access_token'];

    /** @var array<string, mixed> */
    protected $attributes = ['state' => self::NONE];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'allowed_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'lost_at' => 'datetime',
        ];
    }

    public static function forSite(Site $site): self
    {
        return static::query()->where('site_id', $site->id)->first() ?? new self(['site_id' => $site->id]);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Removes the token and every fact about the account; the permission stays. */
    public function clear(string $state = self::NONE, ?string $reason = null): void
    {
        $this->forceFill(['state' => $state] + ($reason === null ? [] : ['lost_at' => now(), 'lost_reason' => $reason]) + self::EMPTY)->save();
    }
}
