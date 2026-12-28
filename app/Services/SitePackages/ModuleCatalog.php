<?php

namespace App\Services\SitePackages;

/**
 * Names, groups and dependencies of the CMS modules Plane knows (config/site_packages.php).
 * Slugs outside the list are allowed everywhere; they just show as their slug.
 */
final class ModuleCatalog
{
    /**
     * @return array<string, array{name: string, category: string, core: bool, requires: list<string>}>
     */
    public static function all(): array
    {
        return (array) config('site_packages.modules', []);
    }

    public static function name(string $slug): string
    {
        return self::all()[$slug]['name'] ?? $slug;
    }

    /**
     * @param  list<string>  $slugs
     */
    public static function names(array $slugs): string
    {
        return implode(', ', array_map(self::name(...), $slugs));
    }

    /**
     * Every module the given one needs, its dependencies' dependencies included.
     *
     * @return list<string>
     */
    public static function requires(string $slug): array
    {
        $found = [];
        $queue = self::all()[$slug]['requires'] ?? [];
        while ($queue !== []) {
            $next = array_shift($queue);
            if (isset($found[$next]) || $next === $slug) {
                continue;
            }
            $found[$next] = true;
            array_push($queue, ...(self::all()[$next]['requires'] ?? []));
        }

        return array_keys($found);
    }

    /**
     * Dependencies that are not in the same set: missing slug => modules that need it.
     *
     * @param  list<string>  $slugs
     * @param  array<string, list<string>>  $limits  modules whose limits are raised => by which add-ons; useless without the module
     * @return array<string, list<string>>
     */
    public static function missingRequirements(array $slugs, array $limits = []): array
    {
        $missing = array_diff_key($limits, array_flip($slugs));
        foreach ($slugs as $slug) {
            foreach (self::requires($slug) as $required) {
                if (! in_array($required, $slugs, true)) {
                    $missing[$required][] = $slug;
                }
            }
        }
        ksort($missing);

        return $missing;
    }

    /**
     * For the package and add-on forms: groups in the order of the Modules tab.
     *
     * @return array<string, array<string, string>> category => [slug => name]
     */
    public static function grouped(): array
    {
        $groups = [];
        foreach (['content', 'catalog', 'commerce', 'marketing', 'forms', 'media', 'analytics', 'seo', 'integrations', 'business'] as $category) {
            foreach (self::all() as $slug => $module) {
                if ($module['category'] === $category) {
                    $groups[$category][$slug] = $module['name'];
                }
            }
        }

        return $groups;
    }
}
