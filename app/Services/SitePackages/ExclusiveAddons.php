<?php

namespace App\Services\SitePackages;

use App\Models\SiteAgreementAddon;

/**
 * Add-ons with the same `exclusive_group` are levels of one thing: an agreement has at
 * most one of them, and one unit of it. Every write of an agreement's add-ons asks here
 * under its locks (SiteAgreementManager); the panel and the request page ask beforehand.
 */
final class ExclusiveAddons
{
    /**
     * Why these rows cannot stand together, one sentence per group; empty = fine.
     *
     * @param  iterable<SiteAgreementAddon>  $rows  with their add-ons
     * @return list<string>
     */
    public static function problems(iterable $rows): array
    {
        $groups = [];
        $problems = [];
        foreach ($rows as $row) {
            $group = $row->addon?->exclusive_group;
            if ($group === null) {
                continue;
            }
            $groups[$group][] = $row->addon->name;
            if ($row->quantity > 1) {
                $problems[] = (string) __('site_packages.errors.addon_single', ['name' => $row->addon->name]);
            }
        }

        foreach ($groups as $names) {
            if (count($names) > 1) {
                sort($names);
                $problems[] = (string) __('site_packages.errors.addon_exclusive', ['list' => implode(', ', $names)]);
            }
        }

        return $problems;
    }

    /**
     * @param  iterable<SiteAgreementAddon>  $rows
     *
     * @throws SiteAgreementRefused
     */
    public static function check(iterable $rows): void
    {
        $problems = self::problems($rows);
        if ($problems !== []) {
            throw new SiteAgreementRefused(implode(' ', $problems));
        }
    }
}
