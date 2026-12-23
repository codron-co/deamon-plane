<?php

namespace App\Services\Comail;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * May our mail server connect to this host for a customer (imapsync)? Only when every address it
 * has is on the public internet, so nobody reaches a container, a neighbour or a metadata service
 * through it. The name is resolved again by the mail server: see docs/security.md.
 */
final class PublicMailHost
{
    /** IPv4 that is not a public unicast address (IANA special-purpose registry). */
    private const V4_CLOSED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Public IPv6 is 2000::/3 only; that leaves out mapped, NAT64, unique local, link-local and multicast. */
    private const V6_OPEN = '2000::/3';

    /** Inside 2000::/3: Teredo and other protocol ranges, documentation, 6to4 (carries an IPv4 address). */
    private const V6_CLOSED = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public function __construct(private readonly DnsResolver $resolver) {}

    /**
     * @throws ComailException `host_not_found` or `host_not_public`
     */
    public function assertPublic(string $host): void
    {
        $addresses = array_map(
            static fn (array $answer): string => (string) ($answer['ip'] ?? ''),
            [...$this->resolver->lookup($host, 'A'), ...$this->resolver->lookup($host, 'AAAA')],
        );
        if ($addresses === []) {
            throw new ComailException('host_not_found', 'IMAP sunucusu bulunamadı. Adresi kontrol edin.');
        }
        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw new ComailException('host_not_public', 'Bu IMAP sunucusuna bağlanılamaz: adresi internete açık bir sunucuyu göstermiyor.');
            }
        }
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! IpUtils::checkIp($ip, self::V4_CLOSED);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && IpUtils::checkIp($ip, self::V6_OPEN)
            && ! IpUtils::checkIp($ip, self::V6_CLOSED);
    }
}
