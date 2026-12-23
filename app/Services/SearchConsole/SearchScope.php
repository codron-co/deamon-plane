<?php

namespace App\Services\SearchConsole;

/**
 * What one site may see: a property of Plane's Google account and the hosts inside it that
 * belong to the site. The property may hold other customers' subdomains, so the hosts are
 * applied to every question and every answer.
 */
final readonly class SearchScope
{
    /**
     * @param  list<string>  $hosts  at least one
     */
    public function __construct(public string $property, public array $hosts) {}

    /**
     * Host and property for a site, in this order: domain property of the host, https
     * URL-prefix property (the host the CMS sends visitors to first), domain property of a
     * parent. Never a public suffix.
     *
     * @param  list<string>  $hosts  the host, then its www twin
     * @param  list<string>  $properties
     */
    public static function find(string $host, array $hosts, array $properties, ?string $canonicalHost, array $parents): ?self
    {
        $prefixes = $hosts;
        if ($canonicalHost !== null && in_array($canonicalHost, $hosts, true)) {
            $prefixes = array_values(array_unique([$canonicalHost, ...$hosts]));
        }

        $candidates = [
            'sc-domain:'.$host,
            ...array_map(static fn (string $prefix): string => 'https://'.$prefix.'/', $prefixes),
            ...array_map(static fn (string $parent): string => 'sc-domain:'.$parent, $parents),
        ];
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $properties, true)) {
                return new self($candidate, $hosts);
            }
        }

        return null;
    }

    /** RE2, anchored at both ends of the host: neither `a.tr.evil.com` nor `x-a.tr` matches `a.tr`. */
    public function pagePattern(): string
    {
        return '^https?://('.implode('|', array_map(static fn (string $host): string => preg_quote($host), $this->hosts)).')(:[0-9]+)?/';
    }

    /** Is this address on one of the site's own hosts? */
    public function owns(mixed $url): bool
    {
        if (! is_string($url) || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && in_array(strtolower($parts['host'] ?? ''), $this->hosts, true);
    }

    /** A URL-prefix property only answers for addresses that start with it. */
    public function covers(string $url): bool
    {
        return str_starts_with($this->property, 'sc-domain:') || str_starts_with($url, $this->property);
    }
}
