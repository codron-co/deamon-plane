<?php

return [
    'title' => 'Software mail',
    'lede' => 'Deamon software emails (password reset, new order/member, weekly report, site status). Separate from Hostinger mailboxes. Settings are pushed to sites over HMAC; per-site notification overrides live on the site detail page.',
    'save' => 'Save',
    'push' => 'Re-push to sites',
    'form_errors' => 'Fix the highlighted fields and try again.',
    'state_label' => 'Status',
    'state_pushed_at' => 'Last push: :time',
    'state' => [
        'unconfigured' => 'Not configured',
        'push_failed' => 'Last push failed · :count sites',
        'not_pushed' => 'Enabled · not pushed to sites',
        'active' => 'Enabled',
    ],
    'state_hint' => [
        'unconfigured' => 'Software mail is off or the SMTP fields are incomplete. Sites cannot send password resets or notifications.',
        'push_failed' => ':count sites did not accept the last settings push, so they are still running on the previous configuration. Sites: :sites',
        'not_pushed' => 'Settings are saved but have never been pushed to a site. Use "Re-push to sites".',
        'active' => 'SMTP is ready and every site accepted the last push.',
    ],
    'smtp' => [
        'title' => 'SMTP',
        'hint' => 'CMS admin software mail and Plane ops alerts use this SMTP. Storefront customer/contact mail stays on the site mail module.',
    ],
    'notifications' => [
        'title' => 'Notifications',
        'hint' => 'Global defaults. Override per site on site detail. cms = sent by the site CMS; plane = sent by Plane.',
        'columns' => [
            'type' => 'Type',
            'scope' => 'Scope',
            'enabled' => 'On',
            'options' => 'Options',
        ],
    ],
    'types' => [
        'password_reset' => [
            'label' => 'Admin password reset',
            'description' => 'CMS admin “forgot password” link.',
        ],
        'admin_welcome' => [
            'label' => 'New admin account',
            'description' => 'Welcome mail when a panel admin is created.',
        ],
        'weekly_visitor_report' => [
            'label' => 'Weekly visitor report',
            'description' => 'Monday 08:00 Europe/Istanbul by default; overridable per site.',
        ],
        'member_new' => [
            'label' => 'New member',
            'description' => 'Storefront customer registration, sent to the site admin.',
        ],
        'order_new' => [
            'label' => 'New order',
            'description' => 'New order, sent to the site admin (customer order mail stays on the site mail module).',
        ],
        'site_published' => [
            'label' => 'Site published',
            'description' => 'The CMS publish switch was turned on.',
        ],
        'site_unpublished' => [
            'label' => 'Site unpublished',
            'description' => 'The CMS publish switch was set to draft.',
        ],
        'site_down' => [
            'label' => 'Site down / unhealthy',
            'description' => 'Agent health failed.',
        ],
        'site_up' => [
            'label' => 'Site recovered',
            'description' => 'Agent health recovered after a failure.',
        ],
        'site_version_update' => [
            'label' => 'Deamon version updated',
            'description' => 'The version in the health answer changed (major / minor / patch threshold).',
        ],
        'deploy_failed' => [
            'label' => 'Deploy failed',
            'description' => 'Coolify deployment failed.',
        ],
        'package_request_new' => [
            'label' => 'New package request',
            'description' => 'A site asked for a package or add-on.',
        ],
        'package_request_receipt' => [
            'label' => 'Package receipt received',
            'description' => 'A site sent the bank receipt of its package request.',
        ],
        'comail_welcome' => [
            'label' => 'CoMail welcome mail',
            'description' => 'Setup guide (webmail, iPhone, Android, Outlook) to every new CoMail mailbox. Not sent for H-Posta migrations.',
        ],
        'site_order_attention' => [
            'label' => 'Site order needs attention',
            'description' => 'A self-service order stopped at a step, could not be suspended or reopened, or its data waits for deletion. Operators only.',
        ],
        'site_assistant_attention' => [
            'label' => 'Site assistant stopped',
            'description' => 'The monthly spend limit is reached (once a month) or the model account refuses calls (once a day). Operators only.',
        ],
        'comail_rate_limited' => [
            'label' => 'CoMail send limit reached',
            'description' => 'A mail domain ran into its hourly send limit; at most one mail a day per domain, to the operators only.',
        ],
    ],
    'fields' => [
        'enabled' => 'Enable software mail',
        'host' => 'SMTP host',
        'port' => 'Port',
        'encryption' => 'Encryption',
        'username' => 'Username',
        'password' => 'Password',
        'password_hint' => 'Paste the SMTP password.',
        'password_saved' => 'A password is stored. Leave blank to keep it.',
        'from_address' => 'From address',
        'from_name' => 'From name',
        'default_admin_recipient' => 'Default recipient',
        'default_admin_recipient_hint' => 'Used when a site has no override. Plane ops users are also included on site down/up mail.',
        'day' => 'Day of week (0=Sun … 1=Mon)',
        'hour' => 'Hour (0–23, Europe/Istanbul)',
        'site_recipient' => 'Site software-mail recipient',
        'site_override' => 'Notification overrides (empty = global)',
        'weekday' => 'Day of week',
        'send_hour' => 'Send hour (Europe/Istanbul)',
        'version_threshold' => 'Notify on',
    ],
    'weekdays' => [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ],
    'version_thresholds' => [
        'patch' => 'Every release (patch and up)',
        'minor' => 'Minor and up',
        'major' => 'Major only',
    ],
    'errors' => [
        'password_required_for_new_host' => 'The SMTP host or port changed. Enter the password again; the saved one is only sent to the saved server.',
    ],
    'flash' => [
        'saved' => 'Software mail settings saved.',
        'saved_push_queued' => 'Software mail settings saved. Push to sites queued.',
        'pushed' => 'Software mail settings re-pushed to :count site(s).',
        'pushed_queued' => 'Re-push to sites queued.',
        'site_saved' => 'Site software-mail overrides saved.',
        'site_push_queued' => 'The push to the site runs in the background; Software mail shows the outcome.',
    ],
    'test' => [
        'button' => 'Send test email',
        'to' => 'Test recipient',
        'to_hint' => 'Defaults to the default recipient above.',
        'subject' => 'Deamon software mail test',
        'body' => 'If you received this message, Plane SMTP settings are working.',
        'sent' => 'Test email sent to :email.',
        'failed' => 'Test email failed. Check SMTP settings.',
        'not_ready' => 'Enable software mail and fill host, username, password, and from address first.',
        'no_recipient' => 'Enter a test recipient or set the default recipient above.',
    ],
    'unsubscribe' => [
        'title' => 'Email preference updated',
        'done' => 'You will no longer receive this type of Plane operations notification.',
        'footer' => 'You are receiving this operations notification as a Plane user.',
        'link' => 'Unsubscribe from this notification type',
    ],
];
