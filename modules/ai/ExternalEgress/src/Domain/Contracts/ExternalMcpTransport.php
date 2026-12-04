<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain\Contracts;

/**
 * Streamable HTTP transport seam for external pinned MCP servers via `Proxyma` (`net-egress`).
 */
interface ExternalMcpTransport
{
    /**
     * Invokes a remote pinned MCP tool over Streamable HTTP (`2026-03-26`).
     *
     * @param array<string, mixed> $arguments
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
    #[\NoDiscard]
    public function callTool(
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        string $bearerToken,
        string $toolName,
        array $arguments,
        int $timeoutMs,
        array $resolvedIps = [],
    ): array;

    /**
     * Fetches remote tool descriptors via MCP `tools/list` over Streamable HTTP (`2026-03-26`).
     *
     * @param list<string> $resolvedIps
     * @return array{
     *   status: int,
     *   jsonrpc_method?: ?string,
     *   method?: ?string,
     *   pinned_ip?: ?string,
     *   tools?: list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     * }
     */
    #[\NoDiscard]
    public function listTools(
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        string $bearerToken,
        int $timeoutMs,
        array $resolvedIps = [],
    ): array;
}
