<?php

namespace App\Services\Agent;

/**
 * Locked CMS agent contract (Task 8 health + Task 11 themes, Deamon v1.2.7).
 * Admin invite mode + password-invite resend (CMS 1.2.18+).
 * Theme git install (CMS 1.2.7+): any github.com owner/name (and https / .git).
 *
 * SoT: deamon `docs/modules/control-plane-agent.md`.
 * Canonical string is HMAC-SHA256 of `{timestamp}.{nonce}.{rawBody}`
 * (empty body `""` for GET). POST signs the compact JSON bytes sent
 * (no pretty-print). Signature is lowercase hex, no `sha256=` prefix.
 * Headers are X-Deamon-* (never X-Control-Plane-*).
 */
final class ControlPlaneAgentContract
{
    public const CMS_VERSION = '1.2.18';

    public const BASE_PATH = '/internal/control/v1';

    public const HEALTH_PATH = '/internal/control/v1/health';

    /** CMS 1.2.16+: sets the publish state (`draft` | `published`). */
    public const SITE_STATUS_PATH = '/internal/control/v1/site/status';

    /** CMS 1.2.27+: sets the site display name (`sites.name`) so a rename needs no env change or redeploy. */
    public const SITE_IDENTITY_PATH = '/internal/control/v1/site/identity';

    /** CMS with `site_requests` in its health: switch, waiting requests and claims of the site assistant. */
    public const SITE_ASSISTANT_PATH = '/internal/control/v1/assistant';

    /** MCP endpoint of one site request; only the key of its claim opens it. */
    public const SITE_ASSISTANT_MCP_PATH = '/mcp/admin/istek/';

    public const THEME_LIST_PATH = '/internal/control/v1/themes';

    public const THEME_INSTALL_PATH = '/internal/control/v1/themes/install';

    public const THEME_UPDATE_PATH = '/internal/control/v1/themes/update';

    public const THEME_ACTIVATE_PATH = '/internal/control/v1/themes/activate';

    /** CMS 1.2.38+: removes an installed, inactive theme (package, git copy, DB row). */
    public const THEME_REMOVE_PATH = '/internal/control/v1/themes/remove';

    /** CMS 1.2.14+: installs the data package (sync.json + data/) from the clone. */
    public const THEME_DATA_INSTALL_PATH = '/internal/control/v1/themes/data-install';

    public const THEME_SYNC_PATH = '/internal/control/v1/themes/sync';

    /** Restores the rows one theme sync task changed (CMS snapshot batch). */
    public const THEME_SYNC_ROLLBACK_PATH = '/internal/control/v1/themes/sync-rollback';

    /**
     * CMS (deamon PR #126): HTTP 409 `{error: theme_sync_locked, retryable: true}` from
     * themes/install, update, activate, data-install, sync and sync-rollback while
     * another theme sync or cleanup holds the site's lock. Nothing changed on the site.
     */
    public const ERROR_THEME_SYNC_LOCKED = 'theme_sync_locked';

    /** Queued theme jobs wait this long before asking a locked site again. */
    public const THEME_SYNC_LOCK_RETRY_SECONDS = 60;

    /** Retries after the first locked answer; the job then fails with a clear message. */
    public const THEME_SYNC_LOCK_MAX_RETRIES = 10;

    public const MAIL_CONFIGURE_PATH = '/internal/control/v1/mail/configure';

    /** CoMail (shared mailcow): enables the CMS `comail` module and tells it where Plane's site API is. */
    public const COMAIL_CONFIGURE_PATH = '/internal/control/v1/comail/configure';

    public const PLATFORM_MAIL_CONFIGURE_PATH = '/internal/control/v1/platform-mail/configure';

    /** CMS 1.2.22+: stores the DeskRon application the admin Support page uses. */
    public const DESKRON_CONFIGURE_PATH = '/internal/control/v1/deskron/configure';

    /** CMS 1.2.76+: Instagram feed module. Plane pushes the OAuth connect URL and, after the OAuth flow, the account token. */
    /** Scraping module: worker URL + per-site token (docs/modules/scraper-credits.md). Body carries a secret: never logged. */
    public const SCRAPING_PATH = '/internal/control/v1/scraping';

    public const INSTAGRAM_OAUTH_CONFIG_PATH = '/internal/control/v1/instagram/oauth-config';

    public const INSTAGRAM_CONNECT_PATH = '/internal/control/v1/instagram/connect';

    public const INSTAGRAM_MIN_VERSION = '1.2.76';

    /** CMS 1.2.89+: Meta deauthorize / data deletion → the site drops the token and every imported post and image. */
    public const INSTAGRAM_DISCONNECT_PATH = '/internal/control/v1/instagram/disconnect';

    public const INSTAGRAM_DISCONNECT_MIN_VERSION = '1.2.89';

    /**
     * CMS 2.0.0+: admin MCP at `/mcp/admin` with its own OAuth 2.1 server. The Deamon MCP gateway
     * (docs/modules/deamon-mcp-gateway.md) links only sites at or above this version; a site with no
     * reported version is probed (`/.well-known/oauth-protected-resource/mcp/admin`) instead.
     */
    public const MCP_GATEWAY_MIN_VERSION = '2.0.0';

    /** Cloudflare Turnstile keys, mode and protected forms (GET/POST); CMS support shows as `turnstile` in health. */
    public const TURNSTILE_PATH = '/internal/control/v1/turnstile';

    /**
     * Trusted agent IPs (GET/POST `{ips: [...]}`): requests from these addresses skip
     * Turnstile verification only. CMS support shows as `trusted_ips` in health.
     */
    public const TRUSTED_IPS_PATH = '/internal/control/v1/trusted-ips';

    /**
     * Site package: POST replaces what the site may use (package, add-ons, modules, limits)
     * under a growing `revision` (lower than stored = 409 `stale_revision`) or clears it with
     * `{"clear": true}`; GET returns the stored snapshot and the current usage. No prices.
     */
    public const ENTITLEMENTS_PATH = '/internal/control/v1/entitlements';

    /** Address of the automation market in Plane (docs/modules/automation-market.md). An older CMS answers 404. */
    public const AUTOMATION_MARKET_CONFIGURE_PATH = '/internal/control/v1/automation-market/configure';

    /** Identity of the site's mobile app (docs/modules/push-gateway.md). An older CMS answers 404. */
    public const SITE_APP_CONFIGURE_PATH = '/internal/control/v1/site-app/configure';

    /**
     * Agent pass: POST issues a one-time browser link that opens a Turnstile-free session
     * (`{ttl_minutes, label}` → `{pass: {url, link_expires_at, expires_at, id}}`), GET lists
     * passes, POST /revoke ends one (`{id}`) or all (`{all: true}`). The url carries a
     * single-use secret: never log or store it. CMS support shows as `agent_pass` in health.
     */
    public const AGENT_PASS_PATH = '/internal/control/v1/agent-pass';

    public const AGENT_PASS_REVOKE_PATH = '/internal/control/v1/agent-pass/revoke';

    /**
     * Bot shield: GET reads the state, POST `{mode: off|observe|enforce|null}` sets Plane's
     * override (null = back to the site owner's setting). Older CMS answers 404.
     */
    public const BOT_SHIELD_PATH = '/internal/control/v1/bot-shield';

    /** CMS 1.2.119+: admin 2FA zorunluluk politikası (GET/POST: required, grace_days). */
    public const TWO_FACTOR_POLICY_PATH = '/internal/control/v1/security/two-factor';

    /** CMS 1.2.49+: reads (GET) and partially sets (POST) search verification + GA4/GTM ids. */
    public const SEARCH_INTEGRATIONS_PATH = '/internal/control/v1/search-integrations';

    public const ADMINS_PATH = '/internal/control/v1/admins';

    /** Module catalog: GET lists installable modules, POST `{slug, enabled}` turns one on (installs with dependencies) or off (data kept). Older CMS answers 404. */
    public const MODULES_PATH = '/internal/control/v1/modules';

    public const HEADER_SITE = 'X-Deamon-Site';

    public const HEADER_TIMESTAMP = 'X-Deamon-Timestamp';

    public const HEADER_NONCE = 'X-Deamon-Nonce';

    public const HEADER_SIGNATURE = 'X-Deamon-Signature';

    public const CANONICAL_FORMAT = 'timestamp.nonce.body';

    public const NONCE_MIN_LENGTH = 8;

    public const NONCE_MAX_LENGTH = 128;

    public const THEME_SOURCE_GIT = 'git';

    public const SYSTEM_THEME_ID = 'default';

    public const SYNC_ACTION_ALL = 'sync_all';

    public const SYNC_ACTION_CAPABILITY = 'capability';

    /** CMS keeps rows the site owner edited after the last sync. */
    public const SYNC_MODE_MERGE = 'merge';

    /** CMS also replaces rows the site owner edited; deletes nothing. */
    public const SYNC_MODE_OVERWRITE = 'overwrite';

    public const SYNC_MODE_RESET = 'reset';

    /**
     * First CMS that keeps site edits on merge and accepts overwrite. Older CMS answers
     * "Sync mode must be merge or reset." to overwrite, and its merge rewrites every row.
     */
    public const THEME_SYNC_EDIT_SAFE_VERSION = '1.2.21';

    /**
     * First CMS whose `/themes/update` keeps theme files the site edited (admin file
     * editor) and reports them as `customizations`. Older CMS replaces the whole theme root.
     */
    public const THEME_UPDATE_KEEPS_CUSTOMIZATIONS_VERSION = '1.2.32';

    public const JSON_ENCODE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Compact JSON bytes for POST bodies. Never pretty-print — the HMAC
     * is over these exact bytes.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function encodeJson(array $payload): string
    {
        $body = json_encode($payload, self::JSON_ENCODE_FLAGS);

        return is_string($body) ? $body : '';
    }

    public static function healthPath(): string
    {
        return self::configuredPath('ops.agent.health_path', self::HEALTH_PATH);
    }

    public static function siteStatusPath(): string
    {
        return self::configuredPath('ops.agent.site_status_path', self::SITE_STATUS_PATH);
    }

    public static function siteIdentityPath(): string
    {
        return self::configuredPath('ops.agent.site_identity_path', self::SITE_IDENTITY_PATH);
    }

    public static function themeListPath(): string
    {
        return self::configuredPath('ops.agent.theme_list_path', self::THEME_LIST_PATH);
    }

    public static function themeInstallPath(): string
    {
        return self::configuredPath('ops.agent.theme_install_path', self::THEME_INSTALL_PATH);
    }

    public static function themeUpdatePath(): string
    {
        return self::configuredPath('ops.agent.theme_update_path', self::THEME_UPDATE_PATH);
    }

    public static function themeActivatePath(): string
    {
        return self::configuredPath('ops.agent.theme_activate_path', self::THEME_ACTIVATE_PATH);
    }

    public static function themeRemovePath(): string
    {
        return self::configuredPath('ops.agent.theme_remove_path', self::THEME_REMOVE_PATH);
    }

    public static function themeDataInstallPath(): string
    {
        return self::configuredPath('ops.agent.theme_data_install_path', self::THEME_DATA_INSTALL_PATH);
    }

    public static function themeSyncPath(): string
    {
        return self::configuredPath('ops.agent.theme_sync_path', self::THEME_SYNC_PATH);
    }

    public static function themeSyncRollbackPath(): string
    {
        return self::configuredPath('ops.agent.theme_sync_rollback_path', self::THEME_SYNC_ROLLBACK_PATH);
    }

    public static function mailConfigurePath(): string
    {
        return self::configuredPath('ops.agent.mail_configure_path', self::MAIL_CONFIGURE_PATH);
    }

    public static function comailConfigurePath(): string
    {
        return self::configuredPath('ops.agent.comail_configure_path', self::COMAIL_CONFIGURE_PATH);
    }

    public static function platformMailConfigurePath(): string
    {
        return self::configuredPath('ops.agent.platform_mail_configure_path', self::PLATFORM_MAIL_CONFIGURE_PATH);
    }

    public static function deskronConfigurePath(): string
    {
        return self::configuredPath('ops.agent.deskron_configure_path', self::DESKRON_CONFIGURE_PATH);
    }

    public static function instagramOAuthConfigPath(): string
    {
        return self::configuredPath('ops.agent.instagram_oauth_config_path', self::INSTAGRAM_OAUTH_CONFIG_PATH);
    }

    public static function instagramConnectPath(): string
    {
        return self::configuredPath('ops.agent.instagram_connect_path', self::INSTAGRAM_CONNECT_PATH);
    }

    public static function instagramDisconnectPath(): string
    {
        return self::configuredPath('ops.agent.instagram_disconnect_path', self::INSTAGRAM_DISCONNECT_PATH);
    }

    public static function searchIntegrationsPath(): string
    {
        return self::configuredPath('ops.agent.search_integrations_path', self::SEARCH_INTEGRATIONS_PATH);
    }

    public static function twoFactorPolicyPath(): string
    {
        return self::configuredPath('ops.agent.two_factor_policy_path', self::TWO_FACTOR_POLICY_PATH);
    }

    public static function turnstilePath(): string
    {
        return self::configuredPath('ops.agent.turnstile_path', self::TURNSTILE_PATH);
    }

    public static function trustedIpsPath(): string
    {
        return self::configuredPath('ops.agent.trusted_ips_path', self::TRUSTED_IPS_PATH);
    }

    public static function entitlementsPath(): string
    {
        return self::configuredPath('ops.agent.entitlements_path', self::ENTITLEMENTS_PATH);
    }

    public static function automationMarketConfigurePath(): string
    {
        return self::configuredPath('ops.agent.automation_market_configure_path', self::AUTOMATION_MARKET_CONFIGURE_PATH);
    }

    public static function agentPassPath(): string
    {
        return self::configuredPath('ops.agent.agent_pass_path', self::AGENT_PASS_PATH);
    }

    public static function agentPassRevokePath(): string
    {
        return self::configuredPath('ops.agent.agent_pass_revoke_path', self::AGENT_PASS_REVOKE_PATH);
    }

    public static function botShieldPath(): string
    {
        return self::configuredPath('ops.agent.bot_shield_path', self::BOT_SHIELD_PATH);
    }

    public static function adminsPath(): string
    {
        return self::configuredPath('ops.agent.admins_path', self::ADMINS_PATH);
    }

    public static function modulesPath(): string
    {
        return self::configuredPath('ops.agent.modules_path', self::MODULES_PATH);
    }

    public static function adminPath(int $adminId): string
    {
        return self::adminsPath().'/'.$adminId;
    }

    public static function adminPasswordPath(int $adminId): string
    {
        return self::adminPath($adminId).'/password';
    }

    /** CMS 1.2.18+: (re)sends the set-password invite mail; Plane never sees the token. */
    public static function adminPasswordInvitePath(int $adminId): string
    {
        return self::adminPath($adminId).'/password-invite';
    }

    /**
     * @return array{theme_id: string, repo: string, ref: string, source: string, sha?: string, clone_token?: string}
     */
    public static function installBody(string $themeId, string $repo, string $ref, ?string $sha = null, ?string $cloneToken = null): array
    {
        $payload = [
            'theme_id' => $themeId,
            'repo' => $repo,
            'ref' => $ref,
            'source' => self::THEME_SOURCE_GIT,
        ];

        if (is_string($sha) && $sha !== '') {
            $payload['sha'] = $sha;
        }

        if (is_string($cloneToken) && $cloneToken !== '') {
            $payload['clone_token'] = $cloneToken;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $preserve
     * @return array{action: string, mode: string, theme_id?: string, capability_id?: string, preserve?: array<string, mixed>}
     */
    public static function syncBody(
        string $themeId,
        string $action = self::SYNC_ACTION_ALL,
        string $mode = self::SYNC_MODE_MERGE,
        ?string $capabilityId = null,
        ?array $preserve = null,
    ): array {
        $payload = [
            'action' => $action,
            'mode' => $mode,
        ];

        if ($themeId !== '') {
            $payload['theme_id'] = $themeId;
        }

        if ($action === self::SYNC_ACTION_CAPABILITY && is_string($capabilityId) && $capabilityId !== '') {
            $payload['capability_id'] = $capabilityId;
        }

        if (is_array($preserve) && $preserve !== []) {
            $payload['preserve'] = $preserve;
        }

        return $payload;
    }

    private static function configuredPath(string $configKey, string $fallback): string
    {
        $path = trim((string) config($configKey, $fallback));

        if ($path === '' || $path[0] !== '/') {
            return $fallback;
        }

        return $path;
    }
}
