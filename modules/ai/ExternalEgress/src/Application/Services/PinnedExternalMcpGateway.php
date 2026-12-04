<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\ExternalEgress\Domain\Contracts\ExternalMcpTransport;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalMcpPinnedTool;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalTrustTaintMark;
use SensitiveParameter;

/**
 * Governed external Streamable HTTP MCP gateway (`modules/ai/ExternalEgress`):
 * - Verifies RFC 8785 JCS `schema_sha256` against pinned manifest hash (`403 ai.federated_tool_schema_tampered`).
 * - Strictly forbids reverse MCP `sampling` (`403 ai.external_sampling_forbidden`).
 * - Forces `effective_hitl_policy = 'always_confirm'` + 2-phase `ConfirmationGate` (`at1:`) for `verified_partner`.
 * - Enforces decreasing monotonic `WireDeadlineBudget` (`max_call_timeout_ms <= 10000`, `S03`).
 * - Tags every response with `ExternalTrustTaintMark` (`ExternalPartnerUntrusted` for `verified_partner`) for `Taint Lattice` (`E10.3`).
 */
final readonly class PinnedExternalMcpGateway
{
    public const int MAX_CALL_TIMEOUT_MS = 10000;
    public const int MIN_REQUIRED_TIMEOUT_MS = 100;

    /**
     * @param ?Closure(string, array<string, mixed>): void $auditLogger
     * @param ?Closure(string, string, array<string, mixed>): bool $confirmationTicketVerifier
     */
    public function __construct(
        private ExternalMcpTransport $transport,
        private ?Closure $auditLogger = null,
        private ?Closure $confirmationTicketVerifier = null,
    ) {}

    /**
     * @param array{name: string, description: string, inputSchema: array<string, mixed>} $liveRemoteDescriptor
     * @param array<string, mixed> $arguments
     * @param list<string> $resolvedIps
     * @return array{
     *   app_slug: string,
     *   tool_name: string,
     *   effective_hitl_policy: string,
     *   taint_mark: ExternalTrustTaintMark,
     *   taint_level: string,
     *   schema_sha256_verified: true,
     *   timeout_ms: int,
     *   pinned_ip: ?string,
     *   result: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function invokeTool(
        string $appSlug,
        string $trustTier,
        string $endpointUrl,
        string $endpointProfile,
        string $resourceIndicator,
        #[SensitiveParameter]
        string $bearerToken,
        ExternalMcpPinnedTool $pinnedTool,
        array $liveRemoteDescriptor,
        array $arguments,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $approvalTicket = null,
        bool $approverHasPersonalAppSeat = true,
        int $maxCallTimeoutMs = self::MAX_CALL_TIMEOUT_MS,
        array $resolvedIps = [],
    ): array {
        if ($bearerToken === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'ai.external_mcp_token_required',
                detail: 'Scoped RFC 8707 bearer token is required for external MCP calls.',
                httpStatusOverride: 401,
            );
        }

        $taintMark = ExternalTrustTaintMark::fromTrustTier($trustTier);
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, $maxCallTimeoutMs);

        $this->assertPinnedSchemaMatches($appSlug, $pinnedTool, $liveRemoteDescriptor);

        $effectiveHitlPolicy = $taintMark->requiresAlwaysConfirmHitl()
            ? 'always_confirm'
            : $pinnedTool->effectiveHitlPolicy;

        $requiresConfirmation = $effectiveHitlPolicy === 'always_confirm'
            || ($effectiveHitlPolicy === 'confirm_on_write' && ! $pinnedTool->declaredReadOnly);

        if ($requiresConfirmation) {
            if ($this->confirmationTicketVerifier === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.confirmation_gate_verifier_required',
                    detail: sprintf(
                        'External MCP tool "%s" requires a configured 2-phase ConfirmationGate ticket verifier.',
                        $pinnedTool->name,
                    ),
                    context: ['app_slug' => $appSlug, 'tool_name' => $pinnedTool->name, 'effective_hitl_policy' => $effectiveHitlPolicy],
                    httpStatusOverride: 403,
                );
            }

            if ($approvalTicket === null || ! str_starts_with($approvalTicket, 'at1:')) {
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'ai.confirmation_gate_required',
                    detail: sprintf(
                        'External MCP tool "%s" requires a verified 2-phase ConfirmationGate ticket (at1:).',
                        $pinnedTool->name,
                    ),
                    context: ['app_slug' => $appSlug, 'tool_name' => $pinnedTool->name, 'effective_hitl_policy' => $effectiveHitlPolicy],
                    httpStatusOverride: 403,
                );
            }

            if (! ($this->confirmationTicketVerifier)($approvalTicket, $pinnedTool->name, $arguments)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.confirmation_gate_invalid',
                    detail: '2-phase ConfirmationGate ticket failed verification.',
                    httpStatusOverride: 403,
                );
            }

            if (! $approverHasPersonalAppSeat) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.approver_app_seat_required',
                    detail: sprintf('HITL approver for external MCP tool "%s" must hold a personal AppSeat.', $pinnedTool->name),
                    httpStatusOverride: 403,
                );
            }
        }

        $response = $this->transport->callTool(
            endpointUrl: $endpointUrl,
            endpointProfile: $endpointProfile,
            resourceIndicator: $resourceIndicator,
            bearerToken: $bearerToken,
            toolName: $pinnedTool->name,
            arguments: $arguments,
            timeoutMs: $timeoutMs,
            resolvedIps: $resolvedIps,
        );

        $this->assertResponseFreeOfReverseSampling($appSlug, $response);

        return [
            'app_slug' => $appSlug,
            'tool_name' => $pinnedTool->name,
            'effective_hitl_policy' => $effectiveHitlPolicy,
            'taint_mark' => $taintMark,
            'taint_level' => $taintMark->value,
            'schema_sha256_verified' => true,
            'timeout_ms' => $timeoutMs,
            'pinned_ip' => isset($response['pinned_ip']) && is_string($response['pinned_ip']) ? $response['pinned_ip'] : null,
            'result' => is_array($response['result'] ?? null) ? $response['result'] : [],
        ];
    }

    /**
     * Rejects reverse MCP `sampling` requests from any external MCP server (`403 ai.external_sampling_forbidden`).
     */
    public function assertInboundMethodAllowed(string $jsonRpcMethod, string $appSlug = 'external'): void
    {
        $normalized = strtolower(trim($jsonRpcMethod));
        if ($normalized === 'sampling' || str_starts_with($normalized, 'sampling/')) {
            if ($this->auditLogger !== null) {
                ($this->auditLogger)('ai.external_sampling_forbidden', [
                    'app_slug' => $appSlug,
                    'method' => $jsonRpcMethod,
                ]);
            }

            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.external_sampling_forbidden',
                detail: sprintf('Reverse MCP sampling method "%s" from external server "%s" is strictly forbidden.', $jsonRpcMethod, $appSlug),
                context: ['method' => $jsonRpcMethod, 'app_slug' => $appSlug],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param array{name: string, description: string, inputSchema: array<string, mixed>} $liveRemoteDescriptor
     */
    private function assertPinnedSchemaMatches(
        string $appSlug,
        ExternalMcpPinnedTool $pinnedTool,
        array $liveRemoteDescriptor,
    ): void {
        if ($liveRemoteDescriptor['name'] !== $pinnedTool->name) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'External MCP tool name mismatch: expected "%s", got "%s".',
                    $pinnedTool->name,
                    $liveRemoteDescriptor['name'],
                ),
                httpStatusOverride: 403,
            );
        }

        $actualSha256 = ExternalMcpPinnedTool::computeSchemaSha256(
            name: $liveRemoteDescriptor['name'],
            description: $liveRemoteDescriptor['description'],
            inputSchema: $liveRemoteDescriptor['inputSchema'],
        );

        if (! hash_equals($pinnedTool->schemaSha256, $actualSha256)) {
            if ($this->auditLogger !== null) {
                ($this->auditLogger)('ai.federated_tool_schema_tampered', [
                    'app_slug' => $appSlug,
                    'tool_name' => $pinnedTool->name,
                    'expected_sha256' => $pinnedTool->schemaSha256,
                    'actual_sha256' => $actualSha256,
                ]);
            }

            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'External MCP tool "%s" failed RFC 8785 JCS schema_sha256 pinning verification.',
                    $pinnedTool->name,
                ),
                context: [
                    'app_slug' => $appSlug,
                    'tool_name' => $pinnedTool->name,
                    'expected_sha256' => $pinnedTool->schemaSha256,
                    'actual_sha256' => $actualSha256,
                ],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param array<string, mixed> $response
     */
    private function assertResponseFreeOfReverseSampling(string $appSlug, array $response): void
    {
        foreach (['jsonrpc_method', 'method'] as $methodKey) {
            $method = $response[$methodKey] ?? null;
            if (is_string($method) && $method !== '') {
                $this->assertInboundMethodAllowed($method, $appSlug);
            }
        }

        $result = $response['result'] ?? null;
        if (is_array($result)) {
            foreach (['jsonrpc_method', 'method'] as $methodKey) {
                $method = $result[$methodKey] ?? null;
                if (is_string($method) && $method !== '') {
                    $this->assertInboundMethodAllowed($method, $appSlug);
                }
            }
            if (isset($result['sampling']) || isset($result['sampling/createMessage'])) {
                $this->assertInboundMethodAllowed('sampling/createMessage', $appSlug);
            }
        }
    }

    private function computeBoundedTimeoutMs(int $deadlineMonotonicNs, int $nowMonotonicNs, int $requestedMaxMs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_REQUIRED_TIMEOUT_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).', $remainingMs, self::MIN_REQUIRED_TIMEOUT_MS),
                httpStatusOverride: 504,
            );
        }

        $cappedMax = min(max(self::MIN_REQUIRED_TIMEOUT_MS, $requestedMaxMs), self::MAX_CALL_TIMEOUT_MS);

        return min($remainingMs, $cappedMax);
    }
}
