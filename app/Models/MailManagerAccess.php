<?php

namespace App\Models;

use App\Models\Scopes\CmsSitesScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's access to one customer: invited, then accepted. Deleting the row ends it at once.
 */
class MailManagerAccess extends Model
{
    use HasUlids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INVITED = 'invited';

    public const STATUS_INVITE_EXPIRED = 'invite_expired';

    /** @var list<string> */
    protected $fillable = ['mail_manager_id', 'site_id', 'invite_token_hash', 'invite_expires_at', 'invited_by', 'accepted_at', 'favorites'];

    /** @var list<string> */
    protected $hidden = ['invite_token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['invite_expires_at' => 'datetime', 'accepted_at' => 'datetime', 'favorites' => 'array'];
    }

    /**
     * @return BelongsTo<MailManager, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(MailManager::class, 'mail_manager_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScope(CmsSitesScope::class);
    }

    public function status(): string
    {
        return match (true) {
            $this->accepted_at !== null => self::STATUS_ACTIVE,
            $this->invite_expires_at !== null && $this->invite_expires_at->isFuture() => self::STATUS_INVITED,
            default => self::STATUS_INVITE_EXPIRED,
        };
    }

    /**
     * Accepted, and both the person and the customer are still open.
     */
    public function isUsable(): bool
    {
        return $this->accepted_at !== null && $this->isOpen();
    }

    public function isOpen(): bool
    {
        return $this->manager instanceof MailManager
            && $this->manager->disabled_at === null
            && $this->site instanceof Site
            && $this->site->isMailOnly()
            && $this->site->mailIsOpen();
    }
}
