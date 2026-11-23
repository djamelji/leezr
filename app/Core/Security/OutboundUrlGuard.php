<?php

namespace App\Core\Security;

/**
 * ADR-866 (Workforce 6.0 phase 0) — single guard for every server-side HTTP call towards a destination chosen by a
 * Company (automation webhooks today; integration webhooks, SFTP and REST connectors later).
 *
 * A destination is accepted only if ALL of these hold:
 *  - scheme https (http only when explicitly allowed for local/testing environments);
 *  - host is a real public name or a strict public IP literal (no localhost, *.local, *.internal, dotless names,
 *    no decimal / octal / hexadecimal IPv4 tricks);
 *  - port in the allowed list (443, 8443 by default);
 *  - EVERY address the host resolves to is public (no loopback, private, link-local / cloud metadata, CGNAT,
 *    benchmark, multicast, reserved, IPv4-mapped IPv6 of those, ULA, IPv6 link-local…);
 *  - host not in the Platform deny list.
 * The caller then connects to the returned PINNED address (no second DNS lookup → no rebinding) and never follows
 * redirects. The check runs when the destination is saved AND before each call.
 */
final class OutboundUrlGuard
{
    /** @var array<int, array{0:string,1:int}> IPv4 + IPv6 CIDR blocks that are never reachable. */
    private const BLOCKED_CIDRS = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['::', 128], ['::1', 128], ['64:ff9b::', 96], ['100::', 64], ['2001:db8::', 32], ['fc00::', 7],
        ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
    ];

    /** @param  (\Closure(string): string[])|null  $resolver  host → list of IP addresses (injectable for tests) */
    public function __construct(private readonly ?\Closure $resolver = null) {}

    /**
     * @throws BlockedDestinationException
     */
    public function check(string $url): ResolvedDestination
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new BlockedDestinationException('invalid_url', 'The URL is not valid.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BlockedDestinationException('credentials_in_url', 'Credentials are not allowed in the URL.');
        }

        $scheme = strtolower($parts['scheme']);
        $allowHttp = (bool) config('security.outbound.allow_http', false);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $allowHttp)) {
            throw new BlockedDestinationException('https_required', 'HTTPS is required.');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $allowedPorts = (array) config('security.outbound.allowed_ports', [443, 8443]);
        if ($allowHttp) {
            $allowedPorts[] = 80;
        }
        if (! in_array($port, array_map('intval', $allowedPorts), true)) {
            throw new BlockedDestinationException('port_not_allowed', 'This port is not allowed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $this->assertHostName($host);
            $ips = $this->resolve($host);
            if ($ips === []) {
                throw new BlockedDestinationException('unresolvable_host', 'The host name does not resolve.');
            }
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new BlockedDestinationException('internal_address', 'This destination is an internal or reserved address.');
            }
        }

        return new ResolvedDestination($scheme, $host, $port, $ips[0], $url);
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        // IPv4-mapped / -compatible IPv6 (::ffff:a.b.c.d) → judge the embedded IPv4.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isPublicIp(inet_ntop(substr($packed, 12)));
        }
        foreach (self::BLOCKED_CIDRS as [$net, $bits]) {
            $netPacked = inet_pton($net);
            if (strlen($netPacked) === strlen($packed) && self::inCidr($packed, $netPacked, $bits)) {
                return false;
            }
        }

        return true;
    }

    private static function inCidr(string $ip, string $net, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if (strncmp($ip, $net, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ip[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    private function assertHostName(string $host): void
    {
        // Numeric / hexadecimal hosts that are not a strict IP literal (2130706433, 0177.0.0.1, 0x7f.1) are refused:
        // resolvers interpret them as IPv4 in surprising ways.
        if (preg_match('/^(0x[0-9a-f]+|[0-9]+)(\.(0x[0-9a-f]+|[0-9]+))*$/i', $host)) {
            throw new BlockedDestinationException('internal_address', 'Numeric host names are not allowed.');
        }
        if (! str_contains($host, '.') || preg_match('/(^|\.)(localhost|local|internal|intranet|home|lan|corp)$/', $host)) {
            throw new BlockedDestinationException('internal_address', 'Internal host names are not allowed.');
        }
        foreach ((array) config('security.outbound.denied_hosts', []) as $denied) {
            $denied = strtolower(trim((string) $denied));
            if ($denied !== '' && ($host === $denied || str_ends_with($host, '.'.$denied))) {
                throw new BlockedDestinationException('denied_host', 'This destination is not allowed.');
            }
        }
    }

    /** @return string[] */
    private function resolve(string $host): array
    {
        if ($this->resolver) {
            return array_values(array_filter(($this->resolver)($host)));
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_unique(array_filter($ips)));
    }
}
