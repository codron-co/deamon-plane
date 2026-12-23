<?php

namespace App\Models;

use App\Models\Scopes\CmsSitesScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one-time password link of a mailbox (App\Services\MailCustomers\MailPasswordLinks).
 */
class MailPasswordLink extends Model
{
    use HasUlids;

    /** @var list<string> */
    protected $fillable = ['site_id', 'address', 'token_hash', 'created_by', 'expires_at', 'used_at'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /**
     * The customer that asked for the link: a Deamon site or a mail-only customer.
     *
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScope(CmsSitesScope::class);
    }
}
