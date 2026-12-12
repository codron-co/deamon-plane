<?php

namespace App\Rules;

use App\Models\SitePackage;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A package (id or slug) this user may give to a site: active, and internal ones
 * only for a Super Admin. The messages name the choices, so an agent or an
 * operator can correct the request without another lookup.
 */
final class SelectableSitePackage implements ValidationRule
{
    /**
     * @param  string|null  $currentId  the package a site already has stays valid after it was deactivated
     */
    public function __construct(private readonly ?User $user, private readonly ?string $currentId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $package = is_string($value) ? SitePackage::findByRef($value) : null;
        if ($package instanceof SitePackage
            && ($package->id === $this->currentId || SitePackage::selectableBy($this->user)->contains('id', $package->id))) {
            return;
        }

        $fail((string) __('site_packages.errors.not_selectable', ['choices' => self::choices($this->user)]));
    }

    public static function requiredMessage(?User $user): string
    {
        return (string) __('site_packages.errors.required', ['choices' => self::choices($user)]);
    }

    private static function choices(?User $user): string
    {
        return SitePackage::selectableBy($user)
            ->map(static fn (SitePackage $package): string => $package->name.' ('.$package->slug.')')
            ->implode(', ') ?: (string) __('ops.none');
    }
}
