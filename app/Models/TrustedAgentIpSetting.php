<?php

namespace App\Models;

use App\Services\TrustedIps\TrustedAgentIpList;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The platform-wide trusted agent IP list (operator's office, Plane and Coolify
 * hosts). Every CMS gets the IPs over the signed agent (POST /trusted-ips) and
 * lets requests from them skip Turnstile verification only. Labels stay here.
 *
 * One row; absent until an operator saves the list for the first time. Until
 * then nothing is pushed.
 */
class TrustedAgentIpSetting extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'entries',
        'ips_hash',
        'updated_by_user_id',
        'last_pushed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entries' => 'array',
            'last_pushed_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return static::query()->first() ?? new self(['entries' => [], 'ips_hash' => TrustedAgentIpList::hash([])]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return list<array{ip: string, label: string|null}>
     */
    public function entryList(): array
    {
        $out = [];
        foreach ((array) $this->entries as $entry) {
            if (is_array($entry) && is_string($entry['ip'] ?? null) && $entry['ip'] !== '') {
                $out[] = [
                    'ip' => $entry['ip'],
                    'label' => is_string($entry['label'] ?? null) && $entry['label'] !== '' ? $entry['label'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * The IPs in the operator's order: exactly what the CMS receives.
     *
     * @return list<string>
     */
    public function ips(): array
    {
        return array_column($this->entryList(), 'ip');
    }

    /**
     * @param  list<array{ip: string, label: string|null}>  $entries  already normalised
     */
    public function replaceEntries(array $entries): void
    {
        $this->entries = $entries;
        $this->ips_hash = TrustedAgentIpList::hash(array_column($entries, 'ip'));
    }
}
