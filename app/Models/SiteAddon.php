<?php

namespace App\Models;

use App\Services\SitePackages\ModuleLimits;
use App\Services\SitePackages\SiteLimits;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A paid add-on: extra modules and/or limit increments per unit on top of a package.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property list<string>|null $modules
 * @property array<string, int>|null $limits
 * @property array<string, array<string, int|null>>|null $module_limits
 * @property string|null $price_monthly
 * @property string|null $price_yearly
 * @property string $currency
 * @property bool $is_internal not offered to site admins; staff can still give it
 * @property bool $is_active
 */
class SiteAddon extends Model
{
    use HasUlids;

    /** What the CMS is told about an add-on; a change here bumps every site that has it. */
    public const ENTITLEMENT_FIELDS = ['name', 'slug', 'modules', 'limits', 'module_limits'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name', 'slug', 'description', 'modules', 'limits', 'module_limits', 'price_monthly', 'price_yearly', 'currency', 'is_internal', 'is_active', 'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'modules' => 'array',
            'limits' => 'array',
            'module_limits' => 'array',
            'price_monthly' => 'decimal:2',
            'price_yearly' => 'decimal:2',
            'is_internal' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * @return HasMany<SiteAgreementAddon, $this>
     */
    public function agreementAddons(): HasMany
    {
        return $this->hasMany(SiteAgreementAddon::class);
    }

    /**
     * @return MorphMany<AuditLog, $this>
     */
    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject');
    }

    /**
     * @return list<string>
     */
    public function moduleSlugs(): array
    {
        return SiteLimits::cleanModules($this->modules ?? []);
    }

    /**
     * @return array<string, int> contract key => increment per unit, only positive ones
     */
    public function limitSteps(): array
    {
        $steps = [];
        foreach (SiteLimits::keys() as $key) {
            $step = (int) ($this->limits[$key] ?? 0);
            if ($step > 0) {
                $steps[$key] = $step;
            }
        }

        return $steps;
    }

    /**
     * @return array<string, array<string, int|null>> module => key => increment per unit, null = makes it unlimited
     */
    public function moduleLimits(): array
    {
        return ModuleLimits::clean($this->module_limits);
    }

    public function priceFor(string $period): ?string
    {
        return $period === SiteAgreement::PERIOD_YEARLY ? $this->price_yearly : $this->price_monthly;
    }

    /** An add-on by id or slug. */
    public static function findByRef(mixed $ref): ?self
    {
        $ref = trim((string) $ref);

        return $ref === '' ? null : self::query()->where('id', $ref)->orWhere('slug', strtolower($ref))->first();
    }
}
