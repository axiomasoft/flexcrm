<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Security;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Anti-SSRF & host allowlist validator for `Proxyma` (`net-egress`) external partner profiles:
 * - Requires HTTPS on port 443 without credentials, fragments, backslashes, or control characters.
 * - Blocks all loopback, private RFC 1918, CGNAT, link-local / cloud metadata, ULA, and multicast IPs:
 *   `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.0.0/16`, `100.64.0.0/10`,
 *   `::1`, `fc00::/7`, `fe80::/10`, `::ffff:0:0/96`, etc.
 * - Enforces strict `webhook_endpoint_profile` / MCP profile host allowlist.
 */
final readonly class AntiSsrfProfileValidator
{
    /** @var list<string> */
    private const array BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '168.63.129.16/32',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** @var list<string> */
    private const array BLOCKED_IPV6_CIDRS = [
        '::/128',
        '::1/128',
        '::/96',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /**
     * @param array<string, list<string>> $profileHostAllowlists Map of `profile_name => list<allowed_hosts>`
     * @param ?Closure(string): list<string> $dnsResolver
     */
    public function __construct(
        private array $profileHostAllowlists = [],
        private ?Closure $dnsResolver = null,
    ) {}

    /**
     * Validates URL, profile host allowlist, and resolved IP addresses.
     *
     * @param list<string> $resolvedIps
     * @param ?list<string> $overrideAllowedHosts
     * @return array{host: string, pinned_ip: string}
     */
    #[\NoDiscard]
    public function validate(
        string $url,
        string $endpointProfile,
        array $resolvedIps = [],
        ?array $overrideAllowedHosts = null,
    ): array {
        if ($url === '' || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f]/', $url) === 1 || str_contains($url, '\\')) {
            throw $this->blocked('egress.invalid_destination_url', 'Destination URL contains forbidden characters or exceeds 8192 bytes.');
        }

        $parts = parse_url($url);
        if (
            ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['port'] ?? 443) !== 443
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw $this->blocked('egress.https_required', 'External partner endpoints strictly require HTTPS on port 443 without credentials or fragments.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw $this->blocked('egress.invalid_destination_url', 'Destination URL host is missing.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicIp($host);
        }

        $allowlist = $overrideAllowedHosts ?? ($this->profileHostAllowlists[$endpointProfile] ?? []);
        $normalizedAllowlist = array_values(array_filter(array_map(
            static fn (string $entry): string => strtolower(trim($entry, "[] \t\n\r\0\x0B")),
            $allowlist,
        ), static fn (string $entry): bool => $entry !== ''));

        if ($normalizedAllowlist === [] || ! in_array($host, $normalizedAllowlist, true)) {
            throw $this->blocked(
                'egress.host_not_allowlisted',
                sprintf('Host "%s" is not in allowlist for Proxyma profile "%s".', $host, $endpointProfile),
            );
        }

        $ips = $resolvedIps;
        if ($ips === [] && filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } elseif ($ips === [] && $this->dnsResolver !== null) {
            $ips = ($this->dnsResolver)($host);
        }

        if ($ips === []) {
            throw $this->blocked(
                'egress.ssrf_blocked',
                sprintf('SSRF guard requires at least one verified public resolved IP for host "%s".', $host),
            );
        }

        $pinnedIp = null;
        foreach ($ips as $ip) {
            $this->assertPublicIp($ip);
            $pinnedIp ??= $ip;
        }

        return [
            'host' => $host,
            'pinned_ip' => $pinnedIp,
        ];
    }

    public function assertPublicIp(string $ip): void
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            throw $this->blocked('egress.ssrf_blocked', sprintf('Invalid IP address "%s".', $ip));
        }

        if (strlen($packed) === 4) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if (self::ipInCidr($packed, $cidr)) {
                    throw $this->blocked('egress.ssrf_blocked', sprintf('SSRF guard blocked private/loopback/link-local IPv4 "%s" (%s).', $ip, $cidr));
                }
            }

            return;
        }

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if (self::ipInCidr($packed, $cidr)) {
                throw $this->blocked('egress.ssrf_blocked', sprintf('SSRF guard blocked private/loopback/link-local IPv6 "%s" (%s).', $ip, $cidr));
            }
        }
    }

    private static function ipInCidr(string $packedIp, string $cidr): bool
    {
        [$subnet, $prefixRaw] = explode('/', $cidr, 2);
        $packedSubnet = @inet_pton($subnet);
        if ($packedSubnet === false || strlen($packedSubnet) !== strlen($packedIp)) {
            return false;
        }

        $prefix = (int) $prefixRaw;
        $fullBytes = intdiv($prefix, 8);
        $remainderBits = $prefix % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedSubnet, 0, $fullBytes)) {
            return false;
        }

        if ($remainderBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainderBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedSubnet[$fullBytes]) & $mask);
    }

    private function blocked(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 403,
        );
    }
}
