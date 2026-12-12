<?php

namespace App\Models;

use App\Services\SitePackages\ModuleLimits;
use App\Services\SitePackages\SiteLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

/**
 * A site package: the modules and limits a customer site may use. There is no
 * default package; a site without an agreement is not limited by Plane.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property bool $all_modules
 * @property list<string>|null $modules
 * @property array<string, array<string, int|null>>|null $module_limits
 * @property string|null $price_monthly
 * @property string|null $price_yearly
 * @property string $currency
 * @property bool $is_internal
 * @property bool $is_active
 */
class SitePackage extends Model
{
    use HasUlids;

    /** What the CMS is told about a package; a change here bumps every site that has it. */
    public const ENTITLEMENT_FIELDS = [
        'name', 'slug', 'all_modules', 'modules', 'page_limit', 'language_limit', 'product_limit',
        'sellable_product_limit', 'blog_post_limit', 'form_limit', 'admin_limit', 'storage_mb',
        'module_limits',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name', 'slug', 'description', 'all_modules', 'modules', 'page_limit', 'language_limit', 'product_limit',
        'sellable_product_limit', 'blog_post_limit', 'form_limit', 'admin_limit', 'storage_mb', 'module_limits',
        'price_monthly', 'price_yearly', 'currency', 'is_internal', 'is_active', 'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'all_modules' => 'boolean',
            'modules' => 'array',
            'page_limit' => 'integer',
            'language_limit' => 'integer',
            'product_limit' => 'integer',
            'sellable_product_limit' => 'integer',
            'blog_post_limit' => 'integer',
            'form_limit' => 'integer',
            'admin_limit' => 'integer',
            'storage_mb' => 'integer',
            'module_limits' => 'array',
            'price_monthly' => 'decimal:2',
            'price_yearly' => 'decimal:2',
            'is_internal' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * @return HasMany<SiteAgreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(SiteAgreement::class);
    }

    /**
     * @return MorphMany<AuditLog, $this>
     */
    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject');
    }

    /**
     * @return array<string, int|null> contract key => limit, null = unlimited
     */
    public function limits(): array
    {
        return array_map(function (string $column): ?int {
            $value = $this->getAttribute($column);

            return $value === null ? null : (int) $value;
        }, SiteLimits::COLUMNS);
    }

    /**
     * @return list<string>
     */
    public function moduleSlugs(): array
    {
        return $this->all_modules ? [] : SiteLimits::cleanModules($this->modules ?? []);
    }

    /**
     * @return array<string, array<string, int|null>> module => key => limit, null = unlimited
     */
    public function moduleLimits(): array
    {
        return ModuleLimits::clean($this->module_limits);
    }

    public function allowsModule(string $slug): bool
    {
        return $this->all_modules || in_array($slug, $this->moduleSlugs(), true);
    }

    /** List price for a period; null = not set (never zero by omission). */
    public function priceFor(string $period): ?string
    {
        return $period === SiteAgreement::PERIOD_YEARLY ? $this->price_yearly : $this->price_monthly;
    }

    /**
     * Packages this user may give to a site: active ones, internal ones only for a Super Admin.
     *
     * @return Collection<int, SitePackage>
     */
    public static function selectableBy(?User $user): Collection
    {
        return self::query()
            ->where('is_active', true)
            ->when(! ($user?->can('ops.packages') ?? false), fn (Builder $query) => $query->where('is_internal', false))
            ->orderBy('sort')
            ->orderBy('name')
            ->get();
    }

    /** A package by id or slug. */
    public static function findByRef(mixed $ref): ?self
    {
        $ref = trim((string) $ref);

        return $ref === '' ? null : self::query()->where('id', $ref)->orWhere('slug', strtolower($ref))->first();
    }
}
