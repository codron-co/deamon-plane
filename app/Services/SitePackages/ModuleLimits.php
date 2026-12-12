<?php

namespace App\Services\SitePackages;

/**
 * Optional numeric limits that belong to one module:
 * {"bot-shield": {"crawler_keys": 2, "crawler_daily": null}}. null is unlimited;
 * what a key means, and its default when it is not sent, is the module's business.
 *
 * Stored and sent sorted, so the same limits in another order are the same value.
 */
final class ModuleLimits
{
    public const KEY_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';

    public const MAX_MODULES = 100;

    public const MAX_KEYS = 50;

    /** Words that mean "unlimited" in the form, besides the translated one. */
    private const UNLIMITED = ['sınırsız', 'sinirsiz', 'unlimited'];

    /**
     * Only well-formed entries, sorted.
     *
     * @return array<string, array<string, int|null>>
     */
    public static function clean(mixed $limits): array
    {
        $clean = [];
        foreach (is_array($limits) ? $limits : [] as $module => $keys) {
            if (! is_array($keys) || preg_match(SiteLimits::MODULE_PATTERN, (string) $module) !== 1) {
                continue;
            }

            foreach ($keys as $key => $value) {
                if (preg_match(self::KEY_PATTERN, (string) $key) === 1 && ($value === null || (is_int($value) && $value >= 0))) {
                    $clean[$module][$key] = $value;
                }
            }

            if (isset($clean[$module])) {
                ksort($clean[$module], SORT_STRING);
            }
        }
        ksort($clean, SORT_STRING);

        return $clean;
    }

    /**
     * Add an add-on's increments × quantity. A key the package does not have starts
     * at 0; unlimited on either side stays unlimited.
     *
     * @param  array<string, array<string, int|null>>  $limits
     * @param  array<string, array<string, int|null>>  $steps
     * @return array<string, array<string, int|null>>
     */
    public static function add(array $limits, array $steps, int $quantity): array
    {
        foreach ($steps as $module => $keys) {
            foreach ($keys as $key => $step) {
                $has = array_key_exists($key, $limits[$module] ?? []);
                $current = $has ? $limits[$module][$key] : 0;
                $limits[$module][$key] = $current === null || $step === null ? null : $current + $step * $quantity;
            }
        }

        return self::clean($limits);
    }

    /**
     * Why this value cannot be stored; null = fine.
     */
    public static function problem(mixed $limits): ?string
    {
        if ($limits === null) {
            return null;
        }
        if (! is_array($limits)) {
            return (string) __('site_packages.errors.module_limits_shape');
        }
        if (count($limits) > self::MAX_MODULES) {
            return (string) __('site_packages.errors.module_limits_many', ['modules' => self::MAX_MODULES, 'keys' => self::MAX_KEYS]);
        }

        foreach ($limits as $module => $keys) {
            if (preg_match(SiteLimits::MODULE_PATTERN, (string) $module) !== 1 || ! is_array($keys)) {
                return (string) __('site_packages.errors.module_limits_entry', ['entry' => (string) $module]);
            }
            if (count($keys) > self::MAX_KEYS) {
                return (string) __('site_packages.errors.module_limits_many', ['modules' => self::MAX_MODULES, 'keys' => self::MAX_KEYS]);
            }

            foreach ($keys as $key => $value) {
                $valid = $value === null || (is_int($value) && $value >= 0 && $value <= SiteLimits::MAX);
                if (preg_match(self::KEY_PATTERN, (string) $key) !== 1 || ! $valid) {
                    return (string) __('site_packages.errors.module_limits_entry', ['entry' => $module.'.'.$key]);
                }
            }
        }

        return null;
    }

    /**
     * The form's text: one `module.key = number` (or "unlimited") per line.
     *
     * @return array{limits: array<string, array<string, int|null>>, error: string|null}
     */
    public static function parse(string $text): array
    {
        $limits = [];
        $lines = preg_split('/\R/u', $text);
        foreach ($lines === false ? [$text] : $lines as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $value = preg_match('/\A([^.=\s]+)\.([^.=\s]+)\s*=\s*(.+)\z/u', $line, $parts) === 1 ? self::value($parts[3]) : false;
            if ($value === false || array_key_exists($parts[2], $limits[$parts[1]] ?? [])) {
                return ['limits' => [], 'error' => (string) __('site_packages.errors.module_limits_line', ['line' => $index + 1, 'text' => mb_strimwidth($line, 0, 80, '…')])];
            }
            $limits[$parts[1]][$parts[2]] = $value;
        }

        return ['limits' => $limits, 'error' => null];
    }

    /**
     * @param  array<string, array<string, int|null>>  $limits
     */
    public static function format(array $limits): string
    {
        $lines = [];
        foreach ($limits as $module => $keys) {
            foreach ($keys as $key => $value) {
                $lines[] = $module.'.'.$key.' = '.($value ?? mb_strtolower((string) __('site_packages.unlimited')));
            }
        }

        return implode("\n", $lines);
    }

    /** false = not a value */
    private static function value(string $text): int|false|null
    {
        $text = trim($text);
        if (preg_match('/\A\d{1,12}\z/', $text) === 1) {
            return (int) $text;
        }

        return in_array(mb_strtolower($text), [...self::UNLIMITED, mb_strtolower((string) __('site_packages.unlimited'))], true) ? null : false;
    }
}
