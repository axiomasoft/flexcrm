<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Http;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\ExternalEgress\Domain\Contracts\ExternalMcpTransport;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Security\AntiSsrfProfileValidator;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Streamable HTTP (`2026-03-26`) MCP client routed exclusively through `Proxyma` (`net-egress`).
 * Enforces Anti-SSRF + allowlist validation, `S04` zero-TX-I/O, RFC 8785 JCS request serialization,
 * and immediate rejection of reverse MCP `sampling` responses.
 */
final readonly class ProxymaStreamableHttpMcpClient implements ExternalMcpTransport
{
    public const string MCP_PROTOCOL_VERSION = '2026-03-26';

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $proxymaHttpTransport
     */
    public function __construct(
        private Closure $proxymaHttpTransport,
        private AntiSsrfProfileValidator $ssrfValidator,
        private ?ConnectionInterface $db = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    public function callTool(
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        #[SensitiveParameter]
        string $bearerToken,
        string $toolName,
        array $arguments,
        int $timeoutMs,
        array $resolvedIps = [],
    ): array {
        return $this->sendJsonRpc(
            endpointUrl: $endpointUrl,
            endpointProfile: $endpointProfile,
            resourceIndicator: $resourceIndicator,
            bearerToken: $bearerToken,
            method: 'tools/call',
            params: [
                'name' => $toolName,
                'arguments' => $arguments,
            ],
            timeoutMs: $timeoutMs,
            resolvedIps: $resolvedIps,
        );
    }

    public function listTools(
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        #[SensitiveParameter]
        string $bearerToken,
        int $timeoutMs,
        array $resolvedIps = [],
    ): array {
        $response = $this->sendJsonRpc(
            endpointUrl: $endpointUrl,
            endpointProfile: $endpointProfile,
            resourceIndicator: $resourceIndicator,
            bearerToken: $bearerToken,
            method: 'tools/list',
            params: [],
            timeoutMs: $timeoutMs,
            resolvedIps: $resolvedIps,
        );

        $rawTools = $response['result']['tools'] ?? [];
        $tools = [];
        if (is_array($rawTools)) {
            foreach ($rawTools as $entry) {
                if (
                    is_array($entry)
                    && is_string($entry['name'] ?? null)
                    && is_string($entry['description'] ?? null)
                    && is_array($entry['inputSchema'] ?? null)
                ) {
                    $tools[] = [
                        'name' => $entry['name'],
                        'description' => $entry['description'],
                        'inputSchema' => $entry['inputSchema'],
                    ];
                }
            }
        }

        return [
            'status' => $response['status'],
            'jsonrpc_method' => $response['jsonrpc_method'] ?? null,
            'method' => $response['method'] ?? null,
            'pinned_ip' => $response['pinned_ip'] ?? null,
            'tools' => $tools,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $resolvedIps
     * @return array{
     *   status: int,
     *   jsonrpc_method?: ?string,
     *   method?: ?string,
     *   pinned_ip?: ?string,
     *   result?: array<string, mixed>,
     *   error?: array<string, mixed>
     * }
     */
    private function sendJsonRpc(
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        #[SensitiveParameter]
        string $bearerToken,
        string $method,
        array $params,
        int $timeoutMs,
        array $resolvedIps,
    ): array {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'external_egress.io_inside_tx_forbidden',
                detail: 'S04 violation: ProxymaStreamableHttpMcpClient must never execute inside an open DB transaction.',
                httpStatusOverride: 500,
            );
        }

        $validated = $this->ssrfValidator->validate($endpointUrl, $endpointProfile, $resolvedIps);
        $boundedTimeout = min(max(1, $timeoutMs), 10000);

        $rpcBody = $this->canonicalizer->canonicalizeValue([
            'jsonrpc' => '2.0',
            'id' => bin2hex(random_bytes(8)),
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ], true);

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::MCP_PROTOCOL_VERSION,
            'Authorization' => 'Bearer '.$bearerToken,
            'X-Proxyma-Profile' => $endpointProfile,
            'X-Proxyma-Resource-Indicator' => $resourceIndicator,
        ];
        if ($validated['pinned_ip'] !== null) {
            $headers['X-Proxyma-Pinned-Ip'] = $validated['pinned_ip'];
        }

        $rawResponse = ($this->proxymaHttpTransport)([
            'method' => 'POST',
            'transport' => 'streamable_http',
            'url' => $endpointUrl,
            'host' => $validated['host'],
            'pinned_ip' => $validated['pinned_ip'],
            'profile' => $endpointProfile,
            'headers' => $headers,
            'body' => $rpcBody,
            'timeout_ms' => $boundedTimeout,
        ]);

        $inboundMethod = $rawResponse['method'] ?? ($rawResponse['jsonrpc_method'] ?? null);
        if (is_string($inboundMethod) && (strtolower($inboundMethod) === 'sampling' || str_starts_with(strtolower($inboundMethod), 'sampling/'))) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.external_sampling_forbidden',
                detail: sprintf('Reverse MCP sampling method "%s" is strictly forbidden.', $inboundMethod),
                httpStatusOverride: 403,
            );
        }

        return [
            'status' => (int) ($rawResponse['status'] ?? 200),
            'jsonrpc_method' => is_string($rawResponse['jsonrpc_method'] ?? null) ? $rawResponse['jsonrpc_method'] : null,
            'method' => is_string($rawResponse['method'] ?? null) ? $rawResponse['method'] : null,
            'pinned_ip' => $validated['pinned_ip'],
            'result' => is_array($rawResponse['result'] ?? null) ? $rawResponse['result'] : [],
            'error' => is_array($rawResponse['error'] ?? null) ? $rawResponse['error'] : [],
        ];
    }
}
