<?php

namespace App\Services\Mail;

/**
 * Software / ops notification keys for Deamon fleet mail (not Hostinger mailboxes).
 */
final class PlatformNotificationCatalog
{
    public const PASSWORD_RESET = 'password_reset';

    public const ADMIN_WELCOME = 'admin_welcome';

    public const WEEKLY_VISITOR_REPORT = 'weekly_visitor_report';

    public const MEMBER_NEW = 'member_new';

    public const ORDER_NEW = 'order_new';

    public const SITE_PUBLISHED = 'site_published';

    public const SITE_UNPUBLISHED = 'site_unpublished';

    public const SITE_DOWN = 'site_down';

    public const SITE_UP = 'site_up';

    public const SITE_VERSION_UPDATE = 'site_version_update';

    public const DEPLOY_FAILED = 'deploy_failed';

    /** A site asked for a package or add-on. */
    public const PACKAGE_REQUEST_NEW = 'package_request_new';

    /** A site sent the bank receipt of its request. */
    public const PACKAGE_REQUEST_RECEIPT = 'package_request_receipt';

    /** Global only (Plane sends it); not a per-site override, ignored by the CMS. */
    public const COMAIL_WELCOME = 'comail_welcome';

    /** A CoMail domain hit its hourly send limit. Operators only, never the site's own recipient. */
    public const COMAIL_RATE_LIMITED = 'comail_rate_limited';

    /** A self-service order needs a person: a failed step, a stuck suspension, data waiting for deletion. Operators only. */
    public const SITE_ORDER_ATTENTION = 'site_order_attention';

    /** The site assistant stopped: monthly spend limit or a problem with the model account. Operators only. */
    public const SITE_ASSISTANT_ATTENTION = 'site_assistant_attention';

    /**
     * @return array<string, array{label: string, description: string, default: bool, scope: string}>
     */
    public static function definitions(): array
    {
        return [
            self::PASSWORD_RESET => [
                'label' => 'Admin password reset',
                'description' => 'CMS admin “forgot password” link.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::ADMIN_WELCOME => [
                'label' => 'New admin account',
                'description' => 'Welcome mail when a panel admin is created.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::WEEKLY_VISITOR_REPORT => [
                'label' => 'Weekly visitor report',
                'description' => 'Monday 08:00 Europe/Istanbul by default; overridable per site.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::MEMBER_NEW => [
                'label' => 'New member',
                'description' => 'Storefront customer registration → site admin.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::ORDER_NEW => [
                'label' => 'New order',
                'description' => 'New order → site admin (customer order mail stays on site mail module).',
                'default' => true,
                'scope' => 'cms',
            ],
            self::SITE_PUBLISHED => [
                'label' => 'Site published',
                'description' => 'CMS publish toggle → Yayında.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::SITE_UNPUBLISHED => [
                'label' => 'Site unpublished',
                'description' => 'CMS publish toggle → Taslak.',
                'default' => true,
                'scope' => 'cms',
            ],
            self::SITE_DOWN => [
                'label' => 'Site down / unhealthy',
                'description' => 'Agent health failed.',
                'default' => true,
                'scope' => 'plane',
            ],
            self::SITE_UP => [
                'label' => 'Site recovered',
                'description' => 'Agent health recovered after a failure.',
                'default' => true,
                'scope' => 'plane',
            ],
            self::SITE_VERSION_UPDATE => [
                'label' => 'Deamon version updated',
                'description' => 'Health deamon_version changed (major / minor / patch threshold).',
                'default' => true,
                'scope' => 'plane',
            ],
            self::DEPLOY_FAILED => [
                'label' => 'Deploy failed',
                'description' => 'Coolify deployment failed.',
                'default' => true,
                'scope' => 'plane',
            ],
            self::PACKAGE_REQUEST_NEW => [
                'label' => 'New package request',
                'description' => 'A site asked for a package or add-on.',
                'default' => true,
                'scope' => 'plane',
            ],
            self::PACKAGE_REQUEST_RECEIPT => [
                'label' => 'Package receipt received',
                'description' => 'A site sent the bank receipt of its package request.',
                'default' => true,
                'scope' => 'plane',
            ],
            self::COMAIL_WELCOME => [
                'label' => 'CoMail welcome mail',
                'description' => 'Setup guide (webmail, iPhone, Android, Outlook) to every new CoMail mailbox. Not sent for H-Posta migrations.',
                'default' => false,
                'scope' => 'comail',
            ],
            self::SITE_ORDER_ATTENTION => [
                'label' => 'Site order needs attention',
                'description' => 'A self-service order stopped at a step, could not be suspended or reopened, or its data waits for deletion. Operators only.',
                'default' => true,
                'scope' => 'comail',
            ],
            self::SITE_ASSISTANT_ATTENTION => [
                'label' => 'Site assistant stopped',
                'description' => 'The monthly spend limit is reached (once a month) or the model account refuses calls (once a day). Operators only.',
                'default' => true,
                'scope' => 'comail',
            ],
            self::COMAIL_RATE_LIMITED => [
                'label' => 'CoMail send limit reached',
                'description' => 'A mail domain ran into its hourly send limit; at most one mail a day per domain, to the operators only.',
                'default' => true,
                'scope' => 'comail',
            ],
        ];
    }

    /**
     * Definitions a site may override (per-site panel); global-only keys are left out.
     *
     * @return array<string, array{label: string, description: string, default: bool, scope: string}>
     */
    public static function siteDefinitions(): array
    {
        return array_filter(self::definitions(), static fn (array $definition): bool => $definition['scope'] !== 'comail');
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultNotifications(): array
    {
        $out = [];
        foreach (self::definitions() as $key => $definition) {
            $out[$key] = ['enabled' => (bool) $definition['default']];
        }

        $out[self::WEEKLY_VISITOR_REPORT] = [
            'enabled' => true,
            'day' => 1,
            'hour' => 8,
        ];

        $out[self::SITE_VERSION_UPDATE] = [
            'enabled' => true,
            'on' => 'patch',
        ];

        return $out;
    }
}
