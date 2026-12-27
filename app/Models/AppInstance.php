<?php

namespace App\Models;

use App\Enums\AppInstanceKind;
use App\Enums\AppInstanceStatus;
use App\Enums\Channel;
use Database\Factories\AppInstanceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One Coolify application: a site's own (`dedicated`) or a shared one (`pool`).
 *
 * `coolify_uuid` is unique, so the database itself refuses a second owner of an
 * application. Dedicated rows mirror `sites.coolify_app_uuid`, written by
 * App\Services\Sites\SiteAppOwnership on every site save; code keeps reading the
 * site column. Sites that already shared a uuid when the table was created have
 * status `conflict`, no `coolify_uuid`, and the shared value in `conflict_uuid`.
 *
 * @property string $id
 * @property AppInstanceKind $kind
 * @property string $name
 * @property Channel|null $channel
 * @property string|null $coolify_uuid
 * @property string|null $conflict_uuid
 * @property AppInstanceStatus $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AppInstance extends Model
{
    /** @use HasFactory<AppInstanceFactory> */
    use HasFactory, HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'name',
        'channel',
        'coolify_uuid',
        'conflict_uuid',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => AppInstanceKind::class,
            'channel' => Channel::class,
            'status' => AppInstanceStatus::class,
        ];
    }

    /**
     * @return HasMany<Site, $this>
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    public function isPool(): bool
    {
        return $this->kind === AppInstanceKind::Pool;
    }
}
