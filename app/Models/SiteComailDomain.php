<?php

namespace App\Models;

use App\Models\Scopes\CmsSitesScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A site's mail domain on the shared CoMail (mailcow) server.
 */
class SiteComailDomain extends Model
{
    use HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    /** DMARC policies a site may pick, loosest first. */
    public const DMARC_POLICIES = ['none', 'quarantine', 'reject'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'site_id',
        'domain',
        'is_primary',
        'status',
        'mailcow_synced_at',
        'mailcow_active',
        'dkim_selector',
        'dkim_txt',
        'dmarc_policy',
        'mta_sts_id',
        'report_auth_at',
        'rate_limit_override',
        'mx_active_at',
        'dns_checked_at',
        'dns_check',
        'last_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'mailcow_synced_at' => 'datetime',
            'mailcow_active' => 'boolean',
            'mx_active_at' => 'datetime',
            'report_auth_at' => 'datetime',
            'rate_limit_override' => 'integer',
            'rate_limit_applied' => 'integer',
            'rate_limit_notified_at' => 'datetime',
            'dns_checked_at' => 'datetime',
            'dns_check' => 'array',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScope(CmsSitesScope::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Switched on in mailcow; false only for an adopted or closed domain.
     */
    public function isMailcowActive(): bool
    {
        return $this->mailcow_active !== false;
    }

    public function mxActive(): bool
    {
        return $this->mx_active_at !== null;
    }

    public function dmarcPolicy(): string
    {
        return in_array($this->dmarc_policy, self::DMARC_POLICIES, true) ? (string) $this->dmarc_policy : 'none';
    }

    /**
     * Counts of the last DNS check: ['ok' => n, 'total' => n].
     *
     * @return array{ok: int, total: int}
     */
    public function dnsSummary(): array
    {
        $records = is_array($this->dns_check['records'] ?? null) ? $this->dns_check['records'] : [];
        $ok = 0;
        foreach ($records as $record) {
            if (is_array($record) && ($record['status'] ?? null) === 'ok') {
                $ok++;
            }
        }

        return ['ok' => $ok, 'total' => count($records)];
    }
}
