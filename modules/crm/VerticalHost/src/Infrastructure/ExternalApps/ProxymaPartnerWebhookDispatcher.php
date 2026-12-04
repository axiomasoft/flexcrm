<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalPayloadFlsProjector;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Governed outbound Standard Webhooks 1.0 dispatcher routed strictly through `Proxyma` (`net-egress`):
 * - Forbids direct HTTP calls bypassing `Proxyma` and forbids DB transaction I/O (`S04`).
 * - Enforces Anti-SSRF IP/CIDR blocking + `webhook_endpoint_profile` host allowlist.
 * - Enforces 4-contour FLS + 152-FZ PII redaction via `ExternalPayloadFlsProjector` prior to signing.
 * - Enforces decreasing monotonic `WireDeadlineBudget` (`S03`).
 */
final readonly class ProxymaPartnerWebhookDispatcher
{
    public const int MAX_TIMEOUT_MS = 10000;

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
     * @param Closure(array<string, mixed>): array<string, mixed> $proxymaTransport
     * @param ?Closure(string): list<string> $dnsResolver
     */
    public function __construct(
        private Closure $proxymaTransport,
        private ExternalPayloadFlsProjector $flsProjector,
        private StandardWebhooksSigner $signer = new StandardWebhooksSigner(),
        private ?ConnectionInterface $db = null,
        private ?Closure $dnsResolver = null,
    ) {}

    /**
     * Dispatches an outbound webhook through `Proxyma` after Anti-SSRF, FLS, and 152-FZ filtering.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $allowlistedHosts
     * @param list<string> $piiAnnotatedFields
     * @param list<string> $resolvedIps
     * @return array{
     *   delivered: bool,
     *   status: int,
     *   webhook_id: string,
     *   pinned_ip: string,
     *   headers: array<string, string>,
     *   canonical_body: string
     * }
     */
    #[\NoDiscard]
    public function dispatch(
        InstalledApp $app,
        string $webhookId,
        string $destinationUrl,
        array $allowlistedHosts,
        array $payload,
        #[SensitiveParameter]
        string $rawSigningSecret,
        int $unixTimestamp,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?ResolvedFieldPolicy $fieldPolicy = null,
        array $piiAnnotatedFields = [],
        array $resolvedIps = [],
        #[SensitiveParameter]
        ?string $previousRawSigningSecret = null,
    ): array {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: 'S04 violation: ProxymaPartnerWebhookDispatcher::dispatch() must never execute inside an open DB transaction.',
                httpStatusOverride: 500,
            );
        }

        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 150, self::MAX_TIMEOUT_MS);
        $validated = $this->validateDestination($destinationUrl, $allowlistedHosts, $resolvedIps);

        $externalRuntime = is_array($app->manifestSnapshot['external_runtime'] ?? null)
            ? $app->manifestSnapshot['external_runtime']
            : [];
        $profile = (string) ($externalRuntime['webhook_endpoint_profile'] ?? '');
        if ($profile === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'webhook.endpoint_profile_missing',
                detail: 'Installed app manifest is missing webhook_endpoint_profile.',
                httpStatusOverride: 403,
            );
        }

        $projectedPayload = $this->flsProjector->projectForExternalApp(
            app: $app,
            payload: $payload,
            fieldPolicy: $fieldPolicy,
            piiAnnotatedFields: $piiAnnotatedFields,
        );

        $signed = $this->signer->sign(
            webhookId: $webhookId,
            unixTimestamp: $unixTimestamp,
            payload: $projectedPayload,
            rawSecret: $rawSigningSecret,
            previousRawSecret: $previousRawSigningSecret,
        );

        $headers = array_merge($signed['headers'], [
            'Content-Type' => 'application/json',
            'X-Proxyma-Profile' => $profile,
            'X-Proxyma-Trust-Tier' => $app->trustTier,
            'X-Proxyma-App-Slug' => $app->slug,
            'X-Proxyma-Pinned-Ip' => $validated['pinned_ip'],
        ]);

        $response = ($this->proxymaTransport)([
            'method' => 'POST',
            'url' => $destinationUrl,
            'host' => $validated['host'],
            'pinned_ip' => $validated['pinned_ip'],
            'profile' => $profile,
            'headers' => $headers,
            'body' => $signed['canonical_body'],
            'timeout_ms' => $timeoutMs,
        ]);

        $status = (int) ($response['status'] ?? 200);

        return [
            'delivered' => $status >= 200 && $status < 300,
            'status' => $status,
            'webhook_id' => $webhookId,
            'pinned_ip' => $validated['pinned_ip'],
            'headers' => $headers,
            'canonical_body' => $signed['canonical_body'],
        ];
    }

    /**
     * @param list<string> $allowlistedHosts
     * @param list<string> $resolvedIps
     * @return array{host: string, pinned_ip: string}
     */
    #[\NoDiscard]
    public function validateDestination(string $url, array $allowlistedHosts, array $resolvedIps = []): array
    {
        if ($url === '' || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f]/', $url) === 1 || str_contains($url, '\\')) {
            throw $this->ssrfBlocked('webhook.invalid_destination_url', 'Webhook destination URL contains forbidden characters or exceeds length limit.');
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
            throw $this->ssrfBlocked('webhook.https_required', 'Webhook destinations strictly require HTTPS on port 443 without credentials or fragments.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw $this->ssrfBlocked('webhook.invalid_destination_url', 'Webhook destination host is missing.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicIp($host);
        }

        $normalizedAllowlist = array_values(array_filter(array_map(
            static fn (string $h): string => strtolower(trim($h, "[] \t\n\r\0\x0B")),
            $allowlistedHosts,
        ), static fn (string $h): bool => $h !== ''));

        if ($normalizedAllowlist === [] || ! in_array($host, $normalizedAllowlist, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'webhook.host_not_allowlisted',
                detail: sprintf('Webhook host "%s" is outside webhook_endpoint_profile allowlist.', $host),
                context: ['host' => $host],
                httpStatusOverride: 403,
            );
        }

        $ips = $resolvedIps;
        if ($ips === [] && filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } elseif ($ips === [] && $this->dnsResolver !== null) {
            $ips = ($this->dnsResolver)($host);
        }

        if ($ips === []) {
            throw $this->ssrfBlocked(
                'webhook.ssrf_blocked',
                sprintf('SSRF guard requires at least one verified public resolved IP for webhook host "%s".', $host),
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
            throw $this->ssrfBlocked('webhook.ssrf_blocked', sprintf('Invalid IP address "%s".', $ip));
        }

        if (strlen($packed) === 4) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if (self::ipInCidr($packed, $cidr)) {
                    throw $this->ssrfBlocked('webhook.ssrf_blocked', sprintf('Blocked private/loopback/link-local IPv4 "%s" (%s).', $ip, $cidr));
                }
            }

            return;
        }

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if (self::ipInCidr($packed, $cidr)) {
                throw $this->ssrfBlocked('webhook.ssrf_blocked', sprintf('Blocked non-public IPv6 "%s" (%s).', $ip, $cidr));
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

    private function ssrfBlocked(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 403,
        );
    }

    private function computeBoundedTimeoutMs(
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $minRequiredMs,
        int $maxAllowedMs,
    ): int {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < $minRequiredMs) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).', $remainingMs, $minRequiredMs),
                httpStatusOverride: 504,
            );
        }

        return min($remainingMs, $maxAllowedMs);
    }
}
