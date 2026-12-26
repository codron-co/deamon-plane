<?php

namespace App\Services\Agent;

use App\Models\SiteAgreement;
use App\Services\SitePackages\SiteLimits;

final class AgentHealthResult
{
    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public readonly string $status,
        public readonly bool $ok,
        public readonly ?string $reason,
        public readonly ?string $deamonVersion,
        public readonly ?string $channelHint,
        public readonly ?string $activeThemeId,
        public readonly ?string $php,
        public readonly ?bool $queueOk,
        public readonly ?int $httpStatus,
        public readonly string $safeMessage,
        public readonly array $summary,
    ) {}

    public static function needsSecret(): self
    {
        return self::skipped(
            AgentHealthStatus::NeedsSecret,
            AgentHealthReason::NeedsSecret,
            'This site has no agent secret. Import does not generate secrets.',
        );
    }

    public static function unknown(string $reason, string $message): self
    {
        return self::skipped(AgentHealthStatus::Unknown, $reason, $message);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromCmsPayload(array $payload, int $httpStatus): self
    {
        $queueOk = self::nullableBool($payload['queue_ok'] ?? null);
        $version = self::nullableString($payload['deamon_version'] ?? $payload['version'] ?? null);
        $reason = $queueOk === false ? AgentHealthReason::QueueUnhealthy : null;
        $ok = $queueOk !== false;

        return new self(
            status: $ok ? AgentHealthStatus::Ok : AgentHealthStatus::Unhealthy,
            ok: $ok,
            reason: $reason,
            deamonVersion: $version,
            channelHint: self::nullableString($payload['channel_hint'] ?? null),
            activeThemeId: self::nullableString($payload['active_theme_id'] ?? null),
            php: self::nullableString($payload['php'] ?? null),
            queueOk: $queueOk,
            httpStatus: $httpStatus,
            safeMessage: $ok ? 'Agent health OK.' : 'CMS reported queue_ok=false.',
            summary: self::summary([
                'ok' => $ok,
                'status' => $ok ? AgentHealthStatus::Ok : AgentHealthStatus::Unhealthy,
                'reason' => $reason,
                'deamon_version' => $version,
                'channel_hint' => self::nullableString($payload['channel_hint'] ?? null),
                'active_theme_id' => self::nullableString($payload['active_theme_id'] ?? null),
                'php' => self::nullableString($payload['php'] ?? null),
                'queue_ok' => $queueOk,
                // CMS publish state (`draft` | `published`), mirrored onto the site
                // by SiteHealthChecker. Absent on CMS older than 1.2.x.
                'site_status' => self::nullableString($payload['site_status'] ?? null),
                // CMS display name (CMS 1.2.27+). SiteHealthChecker pushes Plane's name
                // over the agent when the two drift, so a rename never needs env work.
                'site_name' => self::nullableString($payload['site_name'] ?? null),
                // CMS 2.0.1+: the host the CMS redirects its www twin to (SiteHealthChecker).
                'canonical_host' => self::nullableString($payload['canonical_host'] ?? null),
                // CMS 1.2.30+: false = themes/default on the volume is older than the
                // image seed, so core:: views this CMS needs may be missing. Restart heals it.
                'core_theme_in_sync' => self::nullableBool(is_array($payload['core_theme'] ?? null) ? ($payload['core_theme']['in_sync'] ?? null) : null),
                // CMS 1.2.63+: the Docker host's 1/5/15 min load and CPU count.
                // CoolifyDeployGate holds new builds back while the host is overloaded.
                'host_load' => self::hostLoad($payload['host_load'] ?? null),
                'host_cpus' => self::positiveInt($payload['host_cpus'] ?? null),
                // CMS with Turnstile: state; site keys only (public), never a secret.
                'turnstile' => self::turnstile($payload['turnstile'] ?? null),
                // CMS with the commerce health key: module state and the number of
                // published priced products. Site::isEcommerce() reads it.
                'commerce' => self::commerce($payload['commerce'] ?? null),
                // CMS with the trusted agent IP list: how many entries and when Plane last set them.
                // Its presence is the capability flag (Site::supportsTrustedIps()).
                'trusted_ips' => self::trustedIps($payload['trusted_ips'] ?? null),
                // CMS with the site assistant: switch and how many requests wait. Its presence is the
                // capability flag (Site::reportedSiteRequests()).
                'site_requests' => self::siteRequests($payload['site_requests'] ?? null),
                // CMS with agent passes: capability marker only (Site::supportsAgentPass()).
                'agent_pass' => is_array($payload['agent_pass'] ?? null) ? ['supported' => true] : null,
                // CMS with site packages: presence is the capability flag (Site::supportsEntitlements()).
                'entitlements' => self::entitlements($payload['entitlements'] ?? null),
                'usage' => self::usage($payload['usage'] ?? null),
                // CMS whose image owns the theme-data volume: mounted / writable, and where the
                // active theme's data package is. Its presence lets Plane add the volume.
                'theme_data' => self::themeData($payload['theme_data'] ?? null),
                'http_status' => $httpStatus,
            ]),
        );
    }

    public static function failure(string $reason, string $message, ?int $httpStatus = null): self
    {
        return new self(
            status: AgentHealthStatus::Unhealthy,
            ok: false,
            reason: $reason,
            deamonVersion: null,
            channelHint: null,
            activeThemeId: null,
            php: null,
            queueOk: null,
            httpStatus: $httpStatus,
            safeMessage: $message,
            summary: self::summary([
                'ok' => false,
                'status' => AgentHealthStatus::Unhealthy,
                'reason' => $reason,
                'http_status' => $httpStatus,
            ]),
        );
    }

    private static function skipped(string $status, string $reason, string $message): self
    {
        return new self(
            status: $status,
            ok: false,
            reason: $reason,
            deamonVersion: null,
            channelHint: null,
            activeThemeId: null,
            php: null,
            queueOk: null,
            httpStatus: null,
            safeMessage: $message,
            summary: self::summary([
                'ok' => false,
                'status' => $status,
                'reason' => $reason,
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    /**
     * @return array{enabled: bool, mode: string|null, source: string|null, ready: bool, sitekeys: array<string, string>}|null
     */
    private static function turnstile(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $sitekeys = [];
        foreach ((array) ($value['sitekeys'] ?? []) as $mode => $sitekey) {
            if (is_string($mode) && is_string($sitekey) && preg_match('/\A[0-9A-Za-z_-]{10,100}\z/', $sitekey) === 1) {
                $sitekeys[$mode] = $sitekey;
            }
        }

        return [
            'enabled' => ($value['enabled'] ?? false) === true,
            'mode' => self::nullableString($value['mode'] ?? null),
            'source' => self::nullableString($value['source'] ?? null),
            'ready' => ($value['ready'] ?? false) === true,
            'sitekeys' => $sitekeys,
        ];
    }

    /**
     * @return array{module_enabled: bool, checkout_ready: bool, priced_products: int|null}|null
     */
    private static function commerce(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $priced = $value['priced_products'] ?? null;

        return [
            'module_enabled' => ($value['module_enabled'] ?? false) === true,
            'checkout_ready' => ($value['checkout_ready'] ?? false) === true,
            'priced_products' => is_int($priced) && $priced >= 0 ? $priced : null,
        ];
    }

    /**
     * @return array{count: int, updated_at: string|null}|null
     */
    private static function trustedIps(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $count = $value['count'] ?? null;

        return [
            'count' => is_int($count) && $count >= 0 ? $count : 0,
            'updated_at' => self::nullableString($value['updated_at'] ?? null),
        ];
    }

    /**
     * @return array{module_enabled: bool, assistant: array{enabled: bool, revision: int, waiting: int}|null}|null
     */
    private static function siteRequests(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $assistant = is_array($value['assistant'] ?? null) ? $value['assistant'] : null;

        return [
            'module_enabled' => ($value['module_enabled'] ?? false) === true,
            'assistant' => $assistant === null ? null : [
                'enabled' => ($assistant['enabled'] ?? false) === true,
                'revision' => is_int($assistant['revision'] ?? null) ? max(0, $assistant['revision']) : 0,
                'waiting' => is_int($assistant['waiting'] ?? null) ? max(0, $assistant['waiting']) : 0,
            ],
        ];
    }

    /**
     * @return array{assigned: bool, revision: int, mode: string|null, package: string|null, features?: list<string>}|null
     */
    private static function entitlements(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $revision = $value['revision'] ?? null;
        $mode = $value['mode'] ?? null;

        return [
            'assigned' => ($value['assigned'] ?? false) === true,
            'revision' => is_int($revision) && $revision >= 0 ? $revision : 0,
            'mode' => in_array($mode, SiteAgreement::MODES, true) ? $mode : null,
            'package' => self::nullableString($value['package'] ?? null),
            // Optional body fields this CMS takes; an older one has no list.
            ...(is_array($value['features'] ?? null) ? ['features' => self::features($value['features'])] : []),
        ];
    }

    /**
     * @param  array<mixed>  $value
     * @return list<string>
     */
    private static function features(array $value): array
    {
        $slugs = array_filter(
            array_slice($value, 0, 32),
            static fn (mixed $slug): bool => is_string($slug) && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $slug) === 1,
        );

        return array_values(array_unique($slugs));
    }

    /**
     * Counts per limit; a number the CMS could not work out stays null, never 0.
     *
     * @return array<string, int|null>|null
     */
    private static function usage(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $usage = [];
        foreach ([...SiteLimits::keys(), 'custom_pages'] as $key) {
            $count = $value[$key] ?? null;
            $usage[$key] = is_int($count) && $count >= 0 ? $count : null;
        }

        return $usage;
    }

    private static function summary(array $summary): array
    {
        unset($summary['agent_secret'], $summary['secret'], $summary['CONTROL_PLANE_AGENT_SECRET']);

        return $summary;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<float>|null
     */
    private static function hostLoad(mixed $value): ?array
    {
        if (! is_array($value) || count($value) < 3) {
            return null;
        }

        $load = [];
        foreach (array_slice(array_values($value), 0, 3) as $item) {
            if (! is_int($item) && ! is_float($item)) {
                return null;
            }
            $load[] = max(0.0, (float) $item);
        }

        return $load;
    }

    /**
     * @return array{mounted: bool, writable: bool, package: string|null}|null
     */
    private static function themeData(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $package = $value['package'] ?? null;

        return [
            'mounted' => ($value['mounted'] ?? false) === true,
            'writable' => ($value['writable'] ?? false) === true,
            'package' => in_array($package, ['installed', 'git', 'theme', 'missing'], true) ? $package : null,
        ];
    }

    private static function positiveInt(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    private static function nullableBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        return null;
    }
}
