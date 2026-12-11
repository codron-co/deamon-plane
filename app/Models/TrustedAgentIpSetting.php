<?php

namespace App\Models;

use App\Services\TrustedIps\TrustedAgentIpList;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The platform-wide trusted agent IP list (operator's office, Plane and Coolify
 * hosts). Every CMS gets the IPs over the signed agent (POST /trusted-ips) and
 * lets requests from them skip Turnstile verification only. Labels stay here.
 *
 * One row (`singleton` = 1, unique), absent until an operator saves the list for
 * the first time; until then nothing is pushed. Write it only through
 * saveEntries(), which serialises concurrent saves.
 */
class TrustedAgentIpSetting extends Model
{
    use HasUlids;

    public const SINGLETON = 1;

    private const SAVE_LOCK = 'trusted-agent-ips:save';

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
        return static::query()->where('singleton', self::SINGLETON)->first()
            ?? new self(['entries' => [], 'ips_hash' => TrustedAgentIpList::hash([])]);
    }

    /**
     * Replace the list under a lock and a transaction; the unique `singleton`
     * column keeps a second row out even if the lock is lost.
     *
     * @param  list<array{ip: string, label: string|null}>  $entries  already normalised
     * @param  (callable(self, list<array{ip: string, label: string|null}>|null): void)|null  $afterSave  runs inside the transaction (audit row)
     */
    public static function saveEntries(array $entries, ?int $userId, ?callable $afterSave = null): self
    {
        return Cache::lock(self::SAVE_LOCK, 30)->block(10, static fn (): self => DB::transaction(static function () use ($entries, $userId, $afterSave): self {
            $setting = static::query()->where('singleton', self::SINGLETON)->lockForUpdate()->first();
            $before = $setting?->entryList();

            $setting ??= new self;
            $setting->forceFill(['singleton' => self::SINGLETON]);
            $setting->replaceEntries($entries);
            $setting->updated_by_user_id = $userId;
            $setting->save();

            if ($afterSave !== null) {
                $afterSave($setting, $before);
            }

            return $setting;
        }));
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
