<?php

namespace App\Support;

use App\Enums\OpsRole;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The ops menu as data: sidebar sections, their collapsible groups, and the header links of
 * the open area. Same shape as the Deamon CMS admin menu (docs/ui/deamon-admin-ui.md).
 *
 * @phpstan-type NavLink array{type: 'link', key: string, label: string, icon: string, url: string, active: bool, badge: ?string}
 * @phpstan-type NavGroup array{type: 'group', key: string, label: string, icon: string, active: bool, items: list<NavLink>}
 * @phpstan-type NavSection array{key: string, label: string, items: list<NavLink|NavGroup>}
 */
class OpsNavigation
{
    /**
     * @return list<NavSection>
     */
    public static function sections(Request $request): array
    {
        $user = $request->user();
        $role = $user instanceof User ? $user->opsRole() : null;
        $superAdmin = $role === OpsRole::SuperAdmin;
        $operator = $superAdmin || $role === OpsRole::Operator;
        $dangerous = $user instanceof User && $user->canRunDangerousOps();

        $link = static fn (string $key, string $label, string $icon, string $route, array $patterns, bool $visible = true, ?string $badge = null): ?array => $visible ? [
            'type' => 'link',
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'url' => route($route),
            'active' => $request->routeIs(...$patterns),
            'badge' => $badge,
        ] : null;

        $group = static function (string $key, string $label, string $icon, array $items): ?array {
            $items = array_values(array_filter($items));

            return $items === [] ? null : [
                'type' => 'group',
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'active' => in_array(true, array_column($items, 'active'), true),
                'items' => $items,
            ];
        };

        $sections = [
            ['key' => 'overview', 'label' => __('ops.nav.section_overview'), 'items' => [
                $link('fleet', __('ops.nav.fleet'), 'layout-dashboard', 'ops.fleet', ['ops.fleet']),
                $link('sites', __('ops.nav.sites'), 'globe', 'ops.sites', ['ops.sites*']),
                $link('domains', __('ops.nav.domains'), 'globe-lock', 'ops.domains', ['ops.domains*']),
                $link('themes', __('ops.nav.themes'), 'palette', 'ops.themes', ['ops.themes*']),
            ]],
            ['key' => 'sales', 'label' => __('ops.nav.section_sales'), 'items' => [
                $link('site-packages', __('ops.nav.site_packages'), 'package', 'ops.site-packages.index', ['ops.site-packages*', 'ops.site-addons*', 'ops.site-package-requests*'], true, 'package-requests'),
                $link('site-orders', __('ops.nav.site_orders'), 'shopping-cart', 'ops.site-orders.index', ['ops.site-orders*'], $dangerous),
                $link('automation-market', __('ops.nav.automation_market'), 'zap', 'ops.automation-market.index', ['ops.automation-market.*']),
            ]],
            ['key' => 'infrastructure', 'label' => __('ops.nav.section_infrastructure'), 'items' => [
                $link('rollouts', __('ops.nav.rollouts'), 'rocket', 'ops.rollouts', ['ops.rollouts*']),
                $link('coolify', __('ops.nav.coolify'), 'server', 'ops.coolify.index', ['ops.coolify*']),
                $link('databases', __('ops.nav.databases'), 'database', 'ops.databases.index', ['ops.databases*']),
                $link('cloudflare', __('ops.nav.cloudflare'), 'cloud', 'ops.cloudflare.index', ['ops.cloudflare*']),
                $link('activity', __('ops.nav.activity'), 'history', 'ops.activity', ['ops.activity*']),
            ]],
            ['key' => 'services', 'label' => __('ops.nav.section_services'), 'items' => [
                $group('mail', __('ops.nav.mail'), 'mail', [
                    $link('mail-customers', __('ops.nav.mail_customers'), 'mail', 'ops.mail-customers.index', ['ops.mail-customers*']),
                    $link('mail-servers', __('ops.nav.mail_servers'), 'mail', 'ops.mail-servers.index', ['ops.mail-servers*']),
                    $link('mail-packages', __('ops.nav.mail_packages'), 'mail', 'ops.mail-packages.index', ['ops.mail-packages*']),
                    $link('comail-mailboxes', __('ops.nav.comail_mailboxes'), 'mail', 'ops.comail.mailboxes', ['ops.comail.mailboxes*'], $superAdmin),
                    $link('billing-orders', __('billing.nav.orders'), 'mail', 'ops.billing.orders.index', ['ops.billing.orders*']),
                    $link('billing-settings', __('billing.nav.settings'), 'mail', 'ops.billing.settings.edit', ['ops.billing.settings*']),
                    $link('platform-mail', __('ops.nav.platform_mail'), 'mail', 'ops.platform-mail.edit', ['ops.platform-mail*']),
                ]),
                $group('integrations', __('ops.nav.integrations'), 'plug', [
                    $link('instagram', __('ops.nav.instagram'), 'plug', 'ops.instagram.edit', ['ops.instagram*']),
                    $link('search-console', __('ops.nav.search_console'), 'plug', 'ops.search-console.edit', ['ops.search-console*']),
                    $link('seo-pro', __('ops.nav.seo_pro'), 'plug', 'ops.seo-pro.edit', ['ops.seo-pro*'], $operator),
                    $link('push-gateway', __('ops.nav.push_gateway'), 'plug', 'ops.push-gateway.edit', ['ops.push-gateway*']),
                    $link('deamon-mcp', __('ops.nav.deamon_mcp'), 'plug', 'ops.deamon-mcp.index', ['ops.deamon-mcp*'], $operator),
                    $link('deskron', __('ops.nav.deskron'), 'plug', 'ops.deskron.edit', ['ops.deskron*']),
                ]),
                $link('trusted-ips', __('ops.nav.trusted_ips'), 'shield-check', 'ops.trusted-ips.edit', ['ops.trusted-ips*']),
                $link('settings', __('ops.nav.settings'), 'settings', 'ops.settings', ['ops.settings*']),
            ]],
        ];

        return array_map(static fn (array $section): array => [
            ...$section,
            'items' => array_values(array_filter($section['items'])),
        ], $sections);
    }

    /**
     * Header links: the pages of the open group, otherwise the plain links of the open section.
     * Screens outside the menu (account) show the first section.
     *
     * @param  list<NavSection>  $sections
     * @return list<NavLink>
     */
    public static function topNav(array $sections): array
    {
        foreach ($sections as $section) {
            foreach ($section['items'] as $item) {
                if (! $item['active']) {
                    continue;
                }

                return $item['type'] === 'group' ? $item['items'] : self::links($section);
            }
        }

        return $sections === [] ? [] : self::links($sections[0]);
    }

    /**
     * @param  NavSection  $section
     * @return list<NavLink>
     */
    private static function links(array $section): array
    {
        return array_values(array_filter($section['items'], static fn (array $item): bool => $item['type'] === 'link'));
    }
}
