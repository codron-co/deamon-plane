<?php

namespace App\Services\TrustedIps;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Validates and normalises the trusted agent IP list the same way the CMS does,
 * so an operator sees the error in Plane instead of a failed push on every site.
 *
 * Each entry: an IPv4/IPv6 address or CIDR; IPv4 prefix /24 or narrower, IPv6
 * /48 or narrower, an IPv4-mapped IPv6 network /120 or narrower; at most 50
 * after dedupe. The address (the network address of a CIDR, after unmapping
 * ::ffff:) must be globally routable (FILTER_FLAG_GLOBAL_RANGE: no private,
 * loopback, link-local, CGNAT, documentation or reserved space) and outside
 * Cloudflare's edge ranges. Addresses are rewritten to inet_ntop's canonical
 * form (host bits are kept, like the CMS); the first copy of a duplicate wins
 * (its label is kept, or the first label seen when it had none).
 */
final class TrustedAgentIpList
{
    public const MAX_ENTRIES = 50;

    /** Raw lines accepted before dedupe; anything longer is refused outright. */
    public const MAX_INPUT = 200;

    public const MAX_LABEL = 64;

    public const MIN_PREFIX_V4 = 24;

    public const MIN_PREFIX_V6 = 48;

    /**
     * Cloudflare edge ranges; same list as the CMS `security-alerts.cloudflare_ranges`.
     * The narrowest is IPv4 /22 and IPv6 /32, wider than any accepted entry, so checking
     * the entry's own address is enough.
     */
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * One entry per line: `IP[/prefix] [label]`. A leading `#` comments the line out;
     * `#` or `-` between the IP and the label is dropped (`1.2.3.4 # Ofis`).
     *
     * @return list<array{ip: string, label: string|null}>
     */
    public static function parseText(string $text): array
    {
        $entries = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s+/u', $line, 2) ?: [$line];
            $label = trim((string) ($parts[1] ?? ''));
            $label = trim((string) preg_replace('/\A[#\-–—:|]+/u', '', $label));

            $entries[] = ['ip' => $parts[0], 'label' => $label !== '' ? $label : null];
        }

        return $entries;
    }

    /**
     * Back to the editor's text form.
     *
     * @param  list<array{ip: string, label: string|null}>  $entries
     */
    public static function toText(array $entries): string
    {
        return implode("\n", array_map(
            static fn (array $entry): string => $entry['label'] !== null && $entry['label'] !== '' ? $entry['ip'].' '.$entry['label'] : $entry['ip'],
            $entries,
        ));
    }

    /**
     * @param  array<int|string, mixed>  $input  strings or {ip, label?}
     * @param  string  $field  error key (`ips` for MCP/JSON, `list` for the editor)
     * @return list<array{ip: string, label: string|null}>
     *
     * @throws ValidationException
     */
    public static function normalize(array $input, string $field = 'ips'): array
    {
        if (count($input) > self::MAX_INPUT) {
            throw ValidationException::withMessages([$field => __('trusted_ips.errors.too_many', ['max' => self::MAX_ENTRIES])]);
        }

        $errors = [];
        $byIp = [];
        $position = 0;
        foreach (array_values($input) as $index => $raw) {
            $position = $index + 1;
            [$ip, $label] = self::split($raw);
            if ($ip === null) {
                $errors[] = __('trusted_ips.errors.invalid_entry', ['line' => $position]);

                continue;
            }

            $error = null;
            $canonical = self::canonical($ip, $error);
            if ($canonical === null) {
                $errors[] = __('trusted_ips.errors.'.$error, ['line' => $position, 'ip' => $ip, 'v4' => self::MIN_PREFIX_V4, 'v6' => self::MIN_PREFIX_V6, 'mapped' => 96 + self::MIN_PREFIX_V4]);

                continue;
            }

            if ($label !== null && mb_strlen($label) > self::MAX_LABEL) {
                $errors[] = __('trusted_ips.errors.label_too_long', ['line' => $position, 'max' => self::MAX_LABEL]);

                continue;
            }

            if (! array_key_exists($canonical, $byIp)) {
                $byIp[$canonical] = ['ip' => $canonical, 'label' => $label];
            } elseif ($byIp[$canonical]['label'] === null && $label !== null) {
                $byIp[$canonical]['label'] = $label;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([$field => $errors]);
        }

        if (count($byIp) > self::MAX_ENTRIES) {
            throw ValidationException::withMessages([$field => __('trusted_ips.errors.too_many', ['max' => self::MAX_ENTRIES])]);
        }

        return array_values($byIp);
    }

    /**
     * Canonical `address[/prefix]`, or null with `$error` set to a trusted_ips.errors key.
     */
    public static function canonical(string $value, ?string &$error = null): ?string
    {
        $value = trim($value);
        $parts = explode('/', $value);
        if ($value === '' || count($parts) > 2) {
            $error = 'invalid_ip';

            return null;
        }

        $address = $parts[0];
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            $error = 'invalid_ip';

            return null;
        }

        $packed = @inet_pton($address);
        $normal = $packed === false ? false : @inet_ntop($packed);
        if (! is_string($normal) || $normal === '') {
            $error = 'invalid_ip';

            return null;
        }

        $mapped = strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff");
        $v6 = strlen($packed) === 16;
        $max = $v6 ? 128 : 32;
        $min = $mapped ? 96 + self::MIN_PREFIX_V4 : ($v6 ? self::MIN_PREFIX_V6 : self::MIN_PREFIX_V4);

        $result = $normal;
        if (count($parts) === 2) {
            $prefix = $parts[1];
            if ($prefix === '' || ! ctype_digit($prefix) || strlen($prefix) > 3 || (int) $prefix > $max) {
                $error = 'invalid_prefix';

                return null;
            }

            if ((int) $prefix < $min) {
                $error = 'too_broad';

                return null;
            }

            $result = $normal.'/'.(int) $prefix;
        }

        $plain = $mapped ? (string) inet_ntop(substr($packed, 12)) : $normal;
        if (filter_var($plain, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            $error = 'not_public';

            return null;
        }

        if (IpUtils::checkIp($plain, self::CLOUDFLARE_RANGES)) {
            $error = 'cloudflare';

            return null;
        }

        return $result;
    }

    /**
     * Order-insensitive fingerprint of the pushed IPs: a site whose last accepted
     * list has this hash is up to date.
     *
     * @param  list<string>  $ips
     */
    public static function hash(array $ips): string
    {
        $ips = array_values(array_unique($ips));
        sort($ips, SORT_STRING);

        return hash('sha256', implode("\n", $ips));
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private static function split(mixed $raw): array
    {
        if (is_string($raw)) {
            return [trim($raw) !== '' ? trim($raw) : null, null];
        }

        if (! is_array($raw) || ! is_string($raw['ip'] ?? null) || trim($raw['ip']) === '') {
            return [null, null];
        }

        $unknown = array_diff(array_keys($raw), ['ip', 'label']);
        if ($unknown !== []) {
            return [null, null];
        }

        $label = $raw['label'] ?? null;
        if ($label !== null && ! is_string($label)) {
            return [null, null];
        }

        $label = is_string($label) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $label)) : '';

        return [trim($raw['ip']), $label !== '' ? $label : null];
    }
}
