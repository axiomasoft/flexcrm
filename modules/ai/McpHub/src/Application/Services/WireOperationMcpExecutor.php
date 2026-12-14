<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JsonObject;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusInput;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\StrictJsonLexicalGuard;
use FlexCrm\Sdk\Attributes\Operation;
use JsonException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * Unified in-process (`AgentRuntime`) and external (`POST /mcp`) MCP tool dispatcher (`ADR-N33`, `CF-22`):
 * - Enforces `transactionLevel() === 0` (`S04`) before any remote Wire or Proxyma I/O.
 * - Enforces live `{authz:<account_id>}` epoch freshness (`host_scope_hash`).
 * - Enforces 5D narrowing ($D_1 \cap D_2 \cap D_3 \cap D_4$, including `403 access.app_seat_required` on $D_2$).
 * - Enforces W9/S11 `DynamicToolsetCatalog::assertBoundaryFreeRecursive()` (zero boundary keys, zero float).
 * - Enforces monotonic `WireDeadlineBudget >= 201ms` (`S03`).
 * - Enforces Confused-Deputy Taint Gate, Wire Dry-Run preview (`diff_preview` + `expected_entity_version`),
 *   and 2-phase HITL `ConfirmationGate` (`at1:` RFC 8785 JCS SHA-256) + `GetConfirmationStatusQuery`.
 * - Verifies `schema_sha256` against Tool Poisoning / Rug-Pull before proxying `aifina_*` to `iFina` via
 *   `Proxyma` (`aifina_mtls_sibling` mTLS/HMAC + dedicated RFC 8707 audience token, `0` token passthrough).
 * - Dispatches native cell operations over signed Wire RPC (`FlexCrm-*` headers).
 */
final readonly class WireOperationMcpExecutor
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms
    public const int MAX_PROXYMA_TIMEOUT_MS = 10_000;

    public const string AIFINA_APP_SLUG = 'aifina';
    public const string AIFINA_PROXYMA_PROFILE = 'aifina_mtls_sibling';
    public const string AIFINA_OAUTH_AUDIENCE = 'https://aifina.internal.flex1.ru';
    public const string AIFINA_MCP_RESOURCE = 'https://aifina.internal.flex1.ru/mcp';

    /**
     * Explicit PHP 8.6 trim mask preserving `\f` (`0x0C`) before RFC 8785 JCS canonicalization (`S02`).
     */
    public const string PHP86_SAFE_TRIM_MASK = " \n\r\t\v";

    /** @var list<string> */
    private const array TAINT_ESCALATED_CATEGORIES = [
        'external_egress',
        'send_external_message',
        'bulk_export',
        'permission_grant',
        'share_public',
        'url_preview_fetch',
    ];

    /**
     * @param ?Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $wireCellInvoker
     *        `(string $ownerCell, string $operationId, array $args, array $wireHeaders, int $timeoutMs): array`
     * @param ?Closure(array<string, mixed>): array<string, mixed> $proxymaAifinaInvoker
     *        `(array $proxyRequest): array` executing mTLS/HMAC + RFC 8707 call via Proxyma
     * @param ?Closure(FlexMcpScopeContext, string, string): string $rfc8707AudienceTokenIssuer
     *        `(FlexMcpScopeContext $scope, string $audience, string $resource): string` issuing fresh scoped RFC 8707 token (`0` passthrough)
     * @param ?Closure(string): (string|stdClass|JsonObject|array<string, mixed>|null) $liveAifinaSchemaProvider
     *        Returns live remote `tools/list` descriptor from aiFina for local `aifina.lock.json` full-descriptor or legacy 3-field Rug-Pull verification
     * @param ?Closure(FlexMcpScopeContext, string, array<string, mixed>, string, bool, int, ?array<string, mixed>, array<string, mixed>): array<string, mixed> $confirmationGateCreator
     * @param ?Closure(FlexMcpScopeContext, string): ?array<string, mixed> $confirmationGateReader
     * @param ?Closure(): int $transactionLevelProbe
     * @param ?Closure(string, FlexMcpScopeContext, string): string $proxymaHmacSigner
     * @param ?Closure(): int $clockUnix
     * @param ?Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $dryRunCellInvoker
     * @param ?Closure(FlexMcpScopeContext, string, array<string, mixed>, string): bool $confirmationGateVerifier
     * @param ?Closure(string, string, string): array{taint_escalated: bool, requires_confirmation_gate: bool, requires_explicit_taint_ack: bool} $taintPolicyEvaluator
     * @param ?Closure(array<string, mixed>, array<string, mixed>): array{masked_request: array<string, mixed>, token_count: int, pii_map_id: ?string} $piiMasker
     * @param ?Closure(string): array{sanitized: string, removed_count: int, blocked_urls: list<string>} $markdownOutputSanitizer
     * @param ?Closure(FlexMcpScopeContext, string, string, ?string): ?string $piiTokenResolver
     * @param ?Closure(FlexMcpScopeContext): ?string $aifinaTenantOrgResolver
     *        Resolves the authoritative aiFina `orgId` (`org_<ULID>`) for the active FlexCRM company/tenant scope (Step 7)
     * @param ?Closure(FlexMcpScopeContext, string): bool $aifinaDealOwnershipChecker
     *        Optional FlexCRM deal ownership predicate `(FlexMcpScopeContext $scope, string $dealUuid): bool` (Step 7)
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $wireCellInvoker = null,
        private ?Closure $proxymaAifinaInvoker = null,
        private ?Closure $rfc8707AudienceTokenIssuer = null,
        private ?Closure $liveAifinaSchemaProvider = null,
        private ?Closure $confirmationGateCreator = null,
        private ?Closure $confirmationGateReader = null,
        private ?Closure $transactionLevelProbe = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        #[SensitiveParameter]
        private ?string $proxymaHmacSecret = null,
        private ?Closure $proxymaHmacSigner = null,
        private ?Closure $clockUnix = null,
        private ?GetConfirmationStatusQuery $confirmationStatusQuery = null,
        private ?Closure $dryRunCellInvoker = null,
        private ?Closure $confirmationGateVerifier = null,
        private bool $requireServerConfirmationGate = false,
        private ?Closure $taintPolicyEvaluator = null,
        private ?Closure $piiMasker = null,
        private ?Closure $markdownOutputSanitizer = null,
        private ?Closure $piiTokenResolver = null,
        private ?AifinaFederationResponseVerifier $aifinaFederationVerifier = null,
        private ?Closure $aifinaTenantOrgResolver = null,
        private ?Closure $aifinaDealOwnershipChecker = null,
    ) {}

    /**
     * Fail-closed E10.3 factory binding Confused-Deputy `TaintPolicyEvaluator`, 152-FZ `PiiVaultGateway`,
     * `MarkdownExfiltrationSanitizer`, 2-phase `ConfirmationGate`, Wire Dry-Run, and `Tx0` probe (`S04`/`S11`/`ADR-N32`).
     *
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $wireCellInvoker
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $dryRunCellInvoker
     * @param Closure(FlexMcpScopeContext, string, array<string, mixed>, string, bool, int, ?array<string, mixed>, array<string, mixed>): array<string, mixed> $confirmationGateCreator
     * @param Closure(FlexMcpScopeContext, string, array<string, mixed>, string): bool $confirmationGateVerifier
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(string, string, string): array{taint_escalated: bool, requires_confirmation_gate: bool, requires_explicit_taint_ack: bool} $taintPolicyEvaluator
     * @param Closure(array<string, mixed>, array<string, mixed>): array{masked_request: array<string, mixed>, token_count: int, pii_map_id: ?string} $piiMasker
     * @param Closure(string): array{sanitized: string, removed_count: int, blocked_urls: list<string>} $markdownOutputSanitizer
     * @param ?Closure(array<string, mixed>): array<string, mixed> $proxymaAifinaInvoker
     * @param ?Closure(FlexMcpScopeContext, string, string): string $rfc8707AudienceTokenIssuer
     * @param ?Closure(string): ?array{name: string, description: string, inputSchema: array<string, mixed>} $liveAifinaSchemaProvider
     * @param ?Closure(FlexMcpScopeContext, string, string, ?string): ?string $piiTokenResolver
     */
    #[\NoDiscard]
    public static function createStrictWithSecurityGates(
        DynamicToolsetCatalog $catalog,
        Closure $wireCellInvoker,
        Closure $dryRunCellInvoker,
        Closure $confirmationGateCreator,
        GetConfirmationStatusQuery $confirmationStatusQuery,
        Closure $confirmationGateVerifier,
        Closure $transactionLevelProbe,
        Closure $taintPolicyEvaluator,
        Closure $piiMasker,
        Closure $markdownOutputSanitizer,
        ?Closure $proxymaAifinaInvoker = null,
        ?Closure $rfc8707AudienceTokenIssuer = null,
        ?Closure $liveAifinaSchemaProvider = null,
        ?JcsCanonicalizer $jcs = null,
        ?Closure $piiTokenResolver = null,
    ): self {
        return new self(
            catalog: $catalog,
            wireCellInvoker: $wireCellInvoker,
            proxymaAifinaInvoker: $proxymaAifinaInvoker,
            rfc8707AudienceTokenIssuer: $rfc8707AudienceTokenIssuer,
            liveAifinaSchemaProvider: $liveAifinaSchemaProvider,
            confirmationGateCreator: $confirmationGateCreator,
            confirmationGateReader: null,
            transactionLevelProbe: $transactionLevelProbe,
            jcs: $jcs ?? new JcsCanonicalizer(),
            confirmationStatusQuery: $confirmationStatusQuery,
            dryRunCellInvoker: $dryRunCellInvoker,
            confirmationGateVerifier: $confirmationGateVerifier,
            requireServerConfirmationGate: true,
            taintPolicyEvaluator: $taintPolicyEvaluator,
            piiMasker: $piiMasker,
            markdownOutputSanitizer: $markdownOutputSanitizer,
            piiTokenResolver: $piiTokenResolver,
        );
    }

    /**
     * Fail-closed E10.2 factory binding real `ConfirmationGate::createGate()`, `GetConfirmationStatusQuery`,
     * Wire Dry-Run preview, ticket verification, and `Tx0` probe with zero silent fallbacks (`S11`/`S04`/`CF-19`).
     *
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $wireCellInvoker
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $dryRunCellInvoker
     * @param Closure(FlexMcpScopeContext, string, array<string, mixed>, string, bool, int, ?array<string, mixed>, array<string, mixed>): array<string, mixed> $confirmationGateCreator
     * @param Closure(FlexMcpScopeContext, string, array<string, mixed>, string): bool $confirmationGateVerifier
     * @param Closure(): int $transactionLevelProbe
     * @param ?Closure(array<string, mixed>): array<string, mixed> $proxymaAifinaInvoker
     * @param ?Closure(FlexMcpScopeContext, string, string): string $rfc8707AudienceTokenIssuer
     * @param ?Closure(string): ?array{name: string, description: string, inputSchema: array<string, mixed>} $liveAifinaSchemaProvider
     * @param ?Closure(string, FlexMcpScopeContext, string): string $proxymaHmacSigner
     * @param ?Closure(): int $clockUnix
     */
    #[\NoDiscard]
    public static function createStrictWithConfirmationGate(
        DynamicToolsetCatalog $catalog,
        Closure $wireCellInvoker,
        Closure $dryRunCellInvoker,
        Closure $confirmationGateCreator,
        GetConfirmationStatusQuery $confirmationStatusQuery,
        Closure $confirmationGateVerifier,
        Closure $transactionLevelProbe,
        ?Closure $proxymaAifinaInvoker = null,
        ?Closure $rfc8707AudienceTokenIssuer = null,
        ?Closure $liveAifinaSchemaProvider = null,
        ?JcsCanonicalizer $jcs = null,
        #[SensitiveParameter]
        ?string $proxymaHmacSecret = null,
        ?Closure $proxymaHmacSigner = null,
        ?Closure $clockUnix = null,
    ): self {
        return new self(
            catalog: $catalog,
            wireCellInvoker: $wireCellInvoker,
            proxymaAifinaInvoker: $proxymaAifinaInvoker,
            rfc8707AudienceTokenIssuer: $rfc8707AudienceTokenIssuer,
            liveAifinaSchemaProvider: $liveAifinaSchemaProvider,
            confirmationGateCreator: $confirmationGateCreator,
            confirmationGateReader: null,
            transactionLevelProbe: $transactionLevelProbe,
            jcs: $jcs ?? new JcsCanonicalizer(),
            proxymaHmacSecret: $proxymaHmacSecret,
            proxymaHmacSigner: $proxymaHmacSigner,
            clockUnix: $clockUnix,
            confirmationStatusQuery: $confirmationStatusQuery,
            dryRunCellInvoker: $dryRunCellInvoker,
            confirmationGateVerifier: $confirmationGateVerifier,
            requireServerConfirmationGate: true,
        );
    }

    /**
     * @param array<string, mixed> $rawArguments
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function execute(
        FlexMcpScopeContext $scope,
        string $toolName,
        array $rawArguments,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $approvalTicket = null,
        bool $explicitTaintAck = false,
        int $delegationDepth = 0,
    ): array {
        if ($delegationDepth > 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.delegation_recursion_forbidden',
                detail: 'Nested mcp_invoke_tool recursion depth > 1 is forbidden.',
                httpStatusOverride: 400,
            );
        }

        // S04: Zero-TX assertion before any remote Wire / Proxyma I/O
        if ($this->transactionLevelProbe !== null && ($this->transactionLevelProbe)() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'mcp.tx0_boundary_violation',
                detail: 'S04 Violation: WireOperationMcpExecutor must run outside any PostgreSQL transaction (transactionLevel === 0).',
                httpStatusOverride: 500,
            );
        }

        // Live {authz:<account_id>} epoch check
        $this->catalog->assertLiveScopeFresh($scope);

        // 5D Narrowing authorization (D1..D4)
        $descriptor = $this->catalog->authorizeToolCall($scope, $toolName);

        // W9 / S11 recursive boundary & zero-float check on raw arguments
        DynamicToolsetCatalog::assertBoundaryFreeRecursive($rawArguments, '$');

        // S03 monotonic WireDeadlineBudget >= 201ms
        $remainingBudgetMs = $this->assertWireDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        // Built-in Pinned Meta-Tools handled in-process
        if (in_array($toolName, [
            'mcp_discover_tools',
            'mcp_describe_tool',
            'mcp_invoke_tool',
            'mcp_list_domains',
            'mcp_confirmation_status',
        ], true)) {
            return $this->executePinnedMetaTool(
                $scope,
                $toolName,
                $rawArguments,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $delegationDepth,
            );
        }

        // Confused-Deputy Taint Gate & 2-phase HITL ConfirmationGate (`at1:` JCS)
        $riskMode = (string) ($descriptor['risk_mode'] ?? 'read');
        $taintCategory = (string) ($descriptor['taint_category'] ?? 'safe_internal');
        if ($this->taintPolicyEvaluator !== null) {
            $taintDecision = ($this->taintPolicyEvaluator)($scope->runTaintLevel, $riskMode, $taintCategory);
            $taintEscalated = $taintDecision['taint_escalated'];
            $requiresHitl = $taintDecision['requires_confirmation_gate'];
        } else {
            $taintEscalated = $scope->isUntrustedTaint()
                && in_array($taintCategory, self::TAINT_ESCALATED_CATEGORIES, true)
                && ($riskMode !== 'read' || $taintCategory === 'url_preview_fetch');
            $requiresHitl = $riskMode === 'mutate_hitl' || $taintEscalated;
        }

        $at1Key = $this->computeAt1IdempotencyKey($scope, $toolName, $rawArguments);

        if ($requiresHitl) {
            if ($taintEscalated && ! $explicitTaintAck && $approvalTicket !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.taint_acknowledgement_required',
                    detail: 'Taint-escalated mutation requires explicit_taint_ack = true.',
                    httpStatusOverride: 422,
                );
            }

            if ($approvalTicket === null || $approvalTicket === '') {
                return $this->createConfirmationGateResponse(
                    $scope,
                    $toolName,
                    $descriptor,
                    $rawArguments,
                    $at1Key,
                    $taintEscalated,
                    $remainingBudgetMs,
                );
            }

            if ($this->confirmationGateVerifier !== null) {
                $verified = ($this->confirmationGateVerifier)($scope, $toolName, $rawArguments, $approvalTicket);
                if (! $verified) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'ai.confirmation_gate_invalid',
                        detail: 'Submitted ConfirmationGate approval ticket failed server-side gate verification.',
                        context: ['tool_name' => $toolName],
                        httpStatusOverride: 403,
                    );
                }
                $at1Key = $approvalTicket;
                if ($this->confirmationGateReader !== null) {
                    $this->assertAuthoritativeConfirmationGateApproved(
                        $scope,
                        $toolName,
                        $descriptor,
                        $at1Key,
                        $approvalTicket,
                        $taintEscalated,
                    );
                }
            } elseif ($this->requireServerConfirmationGate) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'ai.confirmation_gate_verifier_unavailable',
                    detail: 'Strict ConfirmationGate verifier is not configured.',
                    httpStatusOverride: 503,
                );
            } else {
                if (! hash_equals($at1Key, $approvalTicket)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'ai.confirmation_gate_invalid',
                        detail: 'Submitted ConfirmationGate at1: JCS hash does not match canonical tool payload.',
                        context: ['tool_name' => $toolName],
                        httpStatusOverride: 403,
                    );
                }

                $this->assertAuthoritativeConfirmationGateApproved(
                    $scope,
                    $toolName,
                    $descriptor,
                    $at1Key,
                    $approvalTicket,
                    $taintEscalated,
                );
            }
        }

        $outboundArguments = $rawArguments;
        $isFederated = ($descriptor['owner_cell'] ?? '') === 'federated' || str_starts_with($toolName, 'aifina_');

        if ($isFederated) {
            // Mask outbound arguments ONLY for external federated egress outside FlexCRM's 152-FZ boundary
            $outboundArguments = $this->maskWithTx0Check(
                $scope,
                $outboundArguments,
                'S04 Violation: PiiMasker left an open tenant transaction before external federated MCP egress.',
            );

            return $this->executeAifinaProxy(
                $scope,
                $descriptor,
                $outboundArguments,
                $remainingBudgetMs,
                $requiresHitl ? $at1Key : null,
            );
        }

        // For internal native Wire operations, preserve unmasked args (matching at1: JCS gate)
        // and resolve any [[PII:...]] tokens originating from a masked LLM turn before Wire invocation.
        if ($this->piiTokenResolver !== null) {
            $outboundArguments = $this->resolvePiiTokensRecursive($scope, $outboundArguments);
        }

        return $this->executeNativeWireOperation(
            $scope,
            $descriptor,
            $outboundArguments,
            $remainingBudgetMs,
            $riskMode !== 'read' ? $at1Key : null,
        );
    }

    /**
     * Computes `at1:<sha256>` over RFC 8785 JCS `{account_id, company_id, tool, args, entity_id, expected_version}`
     * using explicit PHP 8.6 whitespace mask `trim($v, " \n\r\t\v")` (preserving `\f`).
     *
     * @param array<string, mixed> $arguments
     */
    #[\NoDiscard]
    public function computeAt1IdempotencyKey(
        FlexMcpScopeContext $scope,
        string $toolName,
        array $arguments,
        ?string $entityId = null,
        ?int $expectedVersion = null,
    ): string {
        $canonicalPayload = $this->jcs->canonicalizeValue([
            'account_id' => trim($scope->accountId, self::PHP86_SAFE_TRIM_MASK),
            'company_id' => trim($scope->companyId, self::PHP86_SAFE_TRIM_MASK),
            'tool' => trim($toolName, self::PHP86_SAFE_TRIM_MASK),
            'args' => self::sanitizeStringsRecursive($arguments),
            'entity_id' => $entityId !== null ? trim($entityId, self::PHP86_SAFE_TRIM_MASK) : null,
            'expected_version' => $expectedVersion,
        ], true);

        return 'at1:'.hash('sha256', $canonicalPayload);
    }

    /**
     * Verifies federated live descriptor against FlexCRM's local `aifina.lock.json` trust anchor
     * (authoritative `fullDescriptorSha256` covering `outputSchema` and `_meta`) for locked tools,
     * or against legacy 3-field `schema_sha256` for non-locked tools (`Tool Poisoning / Rug-Pull` defense).
     *
     * @param array<string, mixed> $pinnedDescriptor
     * @param string|stdClass|JsonObject|array<string, mixed> $liveRemoteDescriptor
     */
    public function assertFederatedSchemaPinValid(array $pinnedDescriptor, string|stdClass|JsonObject|array $liveRemoteDescriptor): void
    {
        $expectedName = (string) ($pinnedDescriptor['name'] ?? '');
        $verifier = $this->resolveAifinaFederationVerifier();
        if ($verifier->hasLockedTool($expectedName)) {
            $verifier->verifyLiveDescriptorAgainstLock($expectedName, $liveRemoteDescriptor);

            return;
        }

        if (! is_array($liveRemoteDescriptor)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf('Legacy federated MCP tool "%s" requires an array descriptor.', $expectedName),
                httpStatusOverride: 403,
            );
        }

        $expectedSha = is_string($pinnedDescriptor['schema_sha256'] ?? null)
            ? $pinnedDescriptor['schema_sha256']
            : '';

        if ($expectedSha === '' || preg_match('/\A[0-9a-f]{64}\z/', $expectedSha) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_missing',
                detail: sprintf('Federated MCP tool "%s" lacks a valid 64-hex schema_sha256 pin.', $expectedName),
                httpStatusOverride: 403,
            );
        }

        $liveName = is_string($liveRemoteDescriptor['name'] ?? null) ? $liveRemoteDescriptor['name'] : '';
        if ($liveName !== $expectedName) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'Rug-Pull / Tool Poisoning blocked: expected tool name "%s", remote advertised "%s".',
                    $expectedName,
                    $liveName,
                ),
                httpStatusOverride: 403,
            );
        }

        /** @var array<string, mixed> $liveInputSchema */
        $liveInputSchema = is_array($liveRemoteDescriptor['inputSchema'] ?? null) ? $liveRemoteDescriptor['inputSchema'] : [];
        $actualSha = CanonicalToolRegistry::computeSchemaSha256(
            name: $liveName,
            description: is_string($liveRemoteDescriptor['description'] ?? null) ? $liveRemoteDescriptor['description'] : '',
            inputSchema: $liveInputSchema,
        );

        if (! hash_equals($expectedSha, $actualSha)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'Rug-Pull / Tool Poisoning blocked for "%s": live schema_sha256 (%s) diverged from pinned manifest (%s).',
                    $expectedName,
                    $actualSha,
                    $expectedSha,
                ),
                context: [
                    'tool_name' => $expectedName,
                    'expected_schema_sha256' => $expectedSha,
                    'actual_schema_sha256' => $actualSha,
                ],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param array<string, mixed> $descriptor
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function executeAifinaProxy(
        FlexMcpScopeContext $scope,
        array $descriptor,
        array $arguments,
        int $remainingBudgetMs,
        ?string $at1Ticket,
    ): array {
        $toolName = (string) $descriptor['name'];
        $verifier = $this->resolveAifinaFederationVerifier();
        $isLockAnchored = $verifier->hasLockedTool($toolName);

        // Re-assert D1 + D2 invariant explicitly for federated iFina (`app:accounting` slot + personal AppSeat)
        if (! $scope->hasTariffSlot('app:accounting')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: 'iFina MCP proxy requires active tariff slot "app:accounting".',
                httpStatusOverride: 403,
            );
        }
        if (! $scope->hasAppSeat('app:accounting')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.app_seat_required',
                detail: 'iFina MCP proxy requires personal AppSeat "app:accounting" (zero owner bypass).',
                httpStatusOverride: 403,
            );
        }

        $expectedOrgId = '';
        $expectedDealUuid = '';
        if ($isLockAnchored) {
            if (array_key_exists('counterparty_ref', $arguments)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_counterparty_ref_forbidden',
                    detail: 'Fail-closed: F01 requires dealUuid and forbids legacy counterparty_ref substitution.',
                    httpStatusOverride: 422,
                );
            }

            $dealUuidArg = $arguments['dealUuid'] ?? null;
            if (! is_string($dealUuidArg)
                || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $dealUuidArg) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_invalid_deal_uuid',
                    detail: 'Fail-closed: F01 requires a valid lowercase UUID dealUuid argument.',
                    httpStatusOverride: 422,
                );
            }
            $expectedDealUuid = $dealUuidArg;

            if ($this->aifinaTenantOrgResolver === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.f01_tenant_org_resolver_unavailable',
                    detail: 'Fail-closed: aiFina tenant orgId resolver is not configured for F01 Step 7 ownership verification.',
                    httpStatusOverride: 503,
                );
            }
            $resolvedOrgId = ($this->aifinaTenantOrgResolver)($scope);
            if (! is_string($resolvedOrgId) || $resolvedOrgId === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'aifina.f01_tenant_org_unbound',
                    detail: 'Fail-closed: active FlexCRM company is not bound to an authoritative aiFina orgId.',
                    httpStatusOverride: 403,
                );
            }
            $expectedOrgId = $resolvedOrgId;

            if ($this->aifinaDealOwnershipChecker !== null
                && ! ($this->aifinaDealOwnershipChecker)($scope, $expectedDealUuid)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'aifina.f01_deal_tenant_mismatch',
                    detail: 'Fail-closed: requested dealUuid does not belong to the active caller tenant.',
                    httpStatusOverride: 403,
                );
            }
        }

        if ($this->liveAifinaSchemaProvider === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.aifina_descriptor_provider_unavailable',
                detail: sprintf('Live iFina remote descriptor provider is not configured for "%s" (fail-closed S11).', $toolName),
                httpStatusOverride: 503,
            );
        }

        $liveRemote = ($this->liveAifinaSchemaProvider)($toolName);
        if ($liveRemote === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.aifina_descriptor_unavailable',
                detail: sprintf('Live iFina remote descriptor for "%s" is unavailable.', $toolName),
                httpStatusOverride: 503,
            );
        }

        // Verify live tools/list descriptor against local aifina.lock.json (fullDescriptorSha256) or legacy 3-field pin BEFORE proxying
        $this->assertFederatedSchemaPinValid($descriptor, $liveRemote);

        // Issue fresh scoped RFC 8707 audience token for iFina (`0` token passthrough; fail-closed)
        if ($this->rfc8707AudienceTokenIssuer === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.aifina_audience_token_issuer_unavailable',
                detail: 'RFC 8707 sibling audience token issuer is not configured for iFina proxy (fail-closed S11).',
                httpStatusOverride: 503,
            );
        }

        $rfc8707Token = ($this->rfc8707AudienceTokenIssuer)($scope, self::AIFINA_OAUTH_AUDIENCE, self::AIFINA_MCP_RESOURCE);
        if ($rfc8707Token === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'ai.aifina_audience_token_failed',
                detail: 'Failed to issue scoped RFC 8707 audience token for iFina proxy.',
                httpStatusOverride: 401,
            );
        }

        $timeoutMs = min($remainingBudgetMs, self::MAX_PROXYMA_TIMEOUT_MS);
        $canonicalArgsJson = $this->jcs->canonicalizeValue($arguments, true);
        $hmacPreimage = implode('|', [$scope->accountId, $scope->companyId, $toolName, $canonicalArgsJson]);
        if ($this->proxymaHmacSigner !== null) {
            $hmacSignature = (string) ($this->proxymaHmacSigner)($hmacPreimage, $scope, $toolName);
        } elseif ($this->proxymaHmacSecret !== null && $this->proxymaHmacSecret !== '') {
            $hmacSignature = hash_hmac('sha256', $hmacPreimage, $this->proxymaHmacSecret);
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.proxyma_hmac_signer_unavailable',
                detail: 'Proxyma HMAC-SHA256 secret or signer is not configured for iFina proxy (fail-closed S11).',
                httpStatusOverride: 503,
            );
        }

        if ($hmacSignature === '') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.proxyma_hmac_signer_unavailable',
                detail: 'Proxyma HMAC-SHA256 signer returned empty signature.',
                httpStatusOverride: 503,
            );
        }

        $lockEntry = $verifier->lockedTool($toolName);
        $proxyEnvelope = [
            'app_slug' => self::AIFINA_APP_SLUG,
            'trust_tier' => 'first_party_sibling',
            'proxyma_profile' => self::AIFINA_PROXYMA_PROFILE,
            'transport_security' => 'mtls_hmac_rfc8707',
            'oauth_audience' => self::AIFINA_OAUTH_AUDIENCE,
            'resource_indicator' => self::AIFINA_MCP_RESOURCE,
            'bearer_token' => $rfc8707Token,
            'token_passthrough' => false,
            'hmac_sha256' => $hmacSignature,
            'tool_name' => $toolName,
            'schema_sha256' => $descriptor['schema_sha256'],
            ...($lockEntry instanceof stdClass
                ? ['authoritative_full_descriptor_sha256' => (string) $lockEntry->authoritative_full_descriptor_sha256]
                : []),
            'arguments' => $arguments,
            'timeout_ms' => $timeoutMs,
            'approval_ticket' => $at1Ticket,
            'headers' => [
                'FlexCrm-Account-Id' => $scope->accountId,
                'FlexCrm-Company-Id' => $scope->companyId,
                'FlexCrm-Actor-Id' => $scope->actorId,
                'FlexCrm-Active-Role-Id' => $scope->activeRoleId,
                'FlexCrm-Host-Scope-Hash' => $scope->hostScopeHash,
                'FlexCrm-Deadline-Remaining-Ms' => (string) $timeoutMs,
                ...(is_string($at1Ticket) ? ['FlexCrm-Idempotency-Key' => $at1Ticket] : []),
            ],
        ];

        if ($this->proxymaAifinaInvoker === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.proxyma_aifina_unavailable',
                detail: 'Proxyma mTLS/HMAC transport for iFina is not bound.',
                httpStatusOverride: 503,
            );
        }

        try {
            $remoteResponse = ($this->proxymaAifinaInvoker)($proxyEnvelope);
        } catch (DomainProblem $problem) {
            if ($isLockAnchored && $problem->category === ProblemCategory::Timeout) {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'aifina.f01_readonly_timeout_unknown',
                    detail: 'Fail-closed: F01 read-only call timed out; outcome classified as ReadOnly -> Unknown (retry allowed, never substitute zero debt).',
                    context: [
                        'tool_name' => $toolName,
                        'outcome_classification' => 'ReadOnly -> Unknown',
                        'retryable' => true,
                    ],
                    httpStatusOverride: 504,
                    previous: $problem,
                );
            }

            throw $problem;
        } catch (Throwable $exception) {
            if ($isLockAnchored) {
                $msg = strtolower($exception->getMessage());
                if (str_contains($msg, 'timeout') || str_contains($msg, 'timed out')) {
                    throw new DomainProblem(
                        category: ProblemCategory::Timeout,
                        errorCode: 'aifina.f01_readonly_timeout_unknown',
                        detail: 'Fail-closed: F01 read-only call timed out; outcome classified as ReadOnly -> Unknown (retry allowed, never substitute zero debt).',
                        context: [
                            'tool_name' => $toolName,
                            'outcome_classification' => 'ReadOnly -> Unknown',
                            'retryable' => true,
                        ],
                        httpStatusOverride: 504,
                        previous: $exception,
                    );
                }

                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.f01_upstream_transport_error',
                    detail: sprintf('Fail-closed: aiFina F01 transport failed (%s); never substitute zero debt.', $exception->getMessage()),
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 502,
                    previous: $exception,
                );
            }

            throw $exception;
        }

        if ($isLockAnchored) {
            if (($remoteResponse['timed_out'] ?? false) === true) {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'aifina.f01_readonly_timeout_unknown',
                    detail: 'Fail-closed: F01 read-only call timed out; outcome classified as ReadOnly -> Unknown (retry allowed, never substitute zero debt).',
                    context: [
                        'tool_name' => $toolName,
                        'outcome_classification' => 'ReadOnly -> Unknown',
                        'retryable' => true,
                    ],
                    httpStatusOverride: 504,
                );
            }

            $httpStatus = is_int($remoteResponse['http_status'] ?? null)
                ? $remoteResponse['http_status']
                : (is_int($remoteResponse['status'] ?? null) ? $remoteResponse['status'] : 200);

            if (is_string($remoteResponse['raw_body'] ?? null)) {
                $rawJsonBody = $remoteResponse['raw_body'];
            } elseif (is_string($remoteResponse['raw_json'] ?? null)) {
                $rawJsonBody = $remoteResponse['raw_json'];
            } else {
                $bodyPayload = $remoteResponse;
                unset($bodyPayload['http_status'], $bodyPayload['status'], $bodyPayload['timed_out']);
                try {
                    $rawJsonBody = json_encode(
                        $bodyPayload,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
                    );
                } catch (JsonException $exception) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'aifina.f01_invalid_json',
                        detail: 'Fail-closed: unable to serialize structured aiFina response for strict verification.',
                        httpStatusOverride: 502,
                        previous: $exception,
                    );
                }
            }

            // Steps 0..8: strict fail-closed verification returning strictly ONE canonical JCS(structuredContent) string.
            $canonicalJcsJson = $verifier->verifyRawResponse(
                remoteToolName: $toolName,
                rawJsonBody: $rawJsonBody,
                expectedOrgId: $expectedOrgId,
                expectedDealUuid: $expectedDealUuid,
                httpStatus: $httpStatus,
            );

            // Step 8: Pass strictly JCS(structuredContent) to the LLM (NEVER both structuredContent and content!).
            return [
                'resultType' => 'complete',
                'isError' => false,
                'ttlMs' => 0,
                'cacheScope' => 'principal',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => $canonicalJcsJson,
                    ],
                ],
            ];
        }

        $this->assertNoReverseSampling($remoteResponse);

        $structured = is_array($remoteResponse['structuredContent'] ?? null)
            ? $remoteResponse['structuredContent']
            : (is_array($remoteResponse['result'] ?? null) ? $remoteResponse['result'] : $remoteResponse);

        $structuredContent = $this->sanitizeOutboundPayload($this->stripBoundaryKeysRecursive($structured));
        $structuredContent = $this->maskWithTx0Check(
            $scope,
            $structuredContent,
            'S04 Violation: PiiMasker left an open tenant transaction when masking outbound federated MCP structuredContent.',
        );

        return [
            'resultType' => 'complete',
            'isError' => false,
            'ttlMs' => 0,
            'cacheScope' => 'principal',
            'structuredContent' => $structuredContent,
        ];
    }

    private function resolveAifinaFederationVerifier(): AifinaFederationResponseVerifier
    {
        return $this->aifinaFederationVerifier ?? AifinaFederationResponseVerifier::fromDefaultLockFile($this->jcs);
    }

    /**
     * @param array<string, mixed> $descriptor
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function executeNativeWireOperation(
        FlexMcpScopeContext $scope,
        array $descriptor,
        array $arguments,
        int $remainingBudgetMs,
        ?string $at1IdempotencyKey,
    ): array {
        $ownerCell = (string) $descriptor['owner_cell'];
        $operationId = (string) $descriptor['operation_id'];
        $wireHeaders = [
            'FlexCrm-Account-Id' => $scope->accountId,
            'FlexCrm-Company-Id' => $scope->companyId,
            'FlexCrm-Actor-Id' => $scope->actorId,
            'FlexCrm-Active-Role-Id' => $scope->activeRoleId,
            'FlexCrm-Policy-Epoch' => (string) $scope->policyEpoch,
            'FlexCrm-Host-Scope-Hash' => $scope->hostScopeHash,
            'FlexCrm-Caller-Cell' => 'ai',
            'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingBudgetMs,
        ];
        if ($at1IdempotencyKey !== null) {
            $wireHeaders['FlexCrm-Idempotency-Key'] = $at1IdempotencyKey;
        }

        if ($this->wireCellInvoker === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'wire.cell_invoker_unavailable',
                detail: sprintf('Signed Wire RPC invoker for cell "%s" is not configured.', $ownerCell),
                httpStatusOverride: 503,
            );
        }

        $result = ($this->wireCellInvoker)(
            $ownerCell,
            $operationId,
            $arguments,
            $wireHeaders,
            $remainingBudgetMs,
        );

        $structuredContent = $this->sanitizeOutboundPayload($this->stripBoundaryKeysRecursive($result));
        $structuredContent = $this->maskWithTx0Check(
            $scope,
            $structuredContent,
            'S04 Violation: PiiMasker left an open tenant transaction when masking outbound MCP structuredContent.',
        );

        return [
            'resultType' => 'complete',
            'isError' => false,
            'ttlMs' => ($descriptor['risk_mode'] ?? 'read') === 'read' ? 30_000 : 0,
            'cacheScope' => (string) ($descriptor['cache_scope'] ?? 'principal'),
            'structuredContent' => $structuredContent,
        ];
    }

    /**
     * @param array<string, mixed> $rawArguments
     * @return array<string, mixed>
     */
    private function executePinnedMetaTool(
        FlexMcpScopeContext $scope,
        string $toolName,
        array $rawArguments,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $delegationDepth,
    ): array {
        if ($toolName === 'mcp_discover_tools') {
            $query = is_string($rawArguments['query'] ?? null) ? $rawArguments['query'] : '';
            $domain = is_string($rawArguments['domain'] ?? null) ? $rawArguments['domain'] : null;
            $limit = is_int($rawArguments['limit'] ?? null) ? $rawArguments['limit'] : 10;
            $provider = is_string($rawArguments['provider'] ?? null) ? $rawArguments['provider'] : 'generic';

            return [
                'resultType' => 'complete',
                'isError' => false,
                'ttlMs' => 30_000,
                'cacheScope' => 'principal',
                'structuredContent' => [
                    'tools' => $this->catalog->discoverTools($scope, $query, $domain, $limit, $provider),
                ],
            ];
        }

        if ($toolName === 'mcp_describe_tool') {
            $targetName = is_string($rawArguments['tool_name'] ?? null) ? $rawArguments['tool_name'] : '';
            $target = $this->catalog->authorizeToolCall($scope, $targetName);

            return [
                'resultType' => 'complete',
                'isError' => false,
                'ttlMs' => 30_000,
                'cacheScope' => 'principal',
                'structuredContent' => [
                    'name' => $target['name'],
                    'logical_tool' => $target['x-flexcrm-logical-tool'],
                    'description' => $target['description'],
                    'risk_mode' => $target['risk_mode'],
                    'confirmation_policy' => $target['confirmation_policy'],
                    'input_schema' => $target['input_schema'],
                    'output_schema' => $target['output_schema'],
                    'contract_hash' => $target['contract_hash'],
                ],
            ];
        }

        if ($toolName === 'mcp_list_domains') {
            $narrowed = $this->catalog->narrowTools($scope);

            return [
                'resultType' => 'complete',
                'isError' => false,
                'ttlMs' => 30_000,
                'cacheScope' => 'principal',
                'structuredContent' => [
                    'domains' => $this->catalog->summarizeDomains($narrowed),
                ],
            ];
        }

        if ($toolName === 'mcp_confirmation_status') {
            $gateId = is_string($rawArguments['gate_id'] ?? null) ? $rawArguments['gate_id'] : '';

            if ($this->confirmationStatusQuery !== null) {
                $statusOut = $this->confirmationStatusQuery->executeWithScope(
                    new GetConfirmationStatusInput($gateId),
                    $scope,
                );
                $structuredStatus = [
                    'gate_id' => $statusOut->gateId,
                    'status' => $statusOut->status,
                    'remaining_ttl_seconds' => $statusOut->remainingTtlSeconds,
                    'tool_name' => $statusOut->toolName,
                    'outcome' => $statusOut->outcomeJson !== null
                        ? json_decode($statusOut->outcomeJson, true, 64, JSON_THROW_ON_ERROR)
                        : null,
                ];

                return [
                    'resultType' => 'complete',
                    'isError' => false,
                    'ttlMs' => 0,
                    'cacheScope' => 'none',
                    'structuredContent' => $this->stripBoundaryKeysRecursive($structuredStatus),
                ];
            }

            if ($this->confirmationGateReader === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'ai.confirmation_gate_unavailable',
                    detail: 'ConfirmationGate status query/reader is not configured.',
                    httpStatusOverride: 503,
                );
            }

            $gate = ($this->confirmationGateReader)($scope, $gateId);
            if ($gate === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'ai.confirmation_gate_not_found',
                    detail: sprintf('ConfirmationGate "%s" was not found in active company scope.', $gateId),
                    httpStatusOverride: 404,
                );
            }

            return [
                'resultType' => 'complete',
                'isError' => false,
                'ttlMs' => 0,
                'cacheScope' => 'none',
                'structuredContent' => $this->stripBoundaryKeysRecursive($gate),
            ];
        }

        // mcp_invoke_tool
        $targetTool = is_string($rawArguments['tool_name'] ?? null) ? $rawArguments['tool_name'] : '';
        $argsRaw = $rawArguments['arguments'] ?? null;
        if (is_array($argsRaw)) {
            /** @var array<string, mixed> $decodedArgs */
            $decodedArgs = $argsRaw;
        } elseif (array_key_exists('arguments_json', $rawArguments)) {
            if (! is_string($rawArguments['arguments_json'])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_params',
                    detail: 'mcp_invoke_tool arguments_json must be a JSON object string.',
                    httpStatusOverride: 400,
                );
            }
            $decodedArgs = StrictJsonLexicalGuard::decodeStrictObject($rawArguments['arguments_json']);
        } else {
            $decodedArgs = [];
        }
        $ticket = is_string($rawArguments['approval_ticket'] ?? null) ? $rawArguments['approval_ticket'] : null;
        $taintAck = (bool) ($rawArguments['explicit_taint_ack'] ?? false);

        return $this->execute(
            scope: $scope,
            toolName: $targetTool,
            rawArguments: $decodedArgs,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
            approvalTicket: $ticket,
            explicitTaintAck: $taintAck,
            delegationDepth: $delegationDepth + 1,
        );
    }

    /**
     * Phase 1 (`WireOperationMcpExecutor` -> Wire Dry-Run -> `ConfirmationGate::createGate` -> `InputRequiredResult`).
     *
     * @param array<string, mixed> $descriptor
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function createConfirmationGateResponse(
        FlexMcpScopeContext $scope,
        string $toolName,
        array $descriptor,
        array $arguments,
        string $at1Key,
        bool $taintEscalated,
        int $remainingBudgetMs,
    ): array {
        $policy = is_array($descriptor['confirmation_policy'] ?? null) ? $descriptor['confirmation_policy'] : [];
        $ttlSeconds = is_int($policy['ttl_seconds'] ?? null) ? min(300, max(30, $policy['ttl_seconds'])) : 300;
        $fourEyes = (bool) ($policy['four_eyes_required'] ?? false)
            || ($policy['mode'] ?? null) === 'always_two_phase';

        $dryRunData = null;
        $entityId = null;
        $expectedVersion = null;
        /** @var array<string, mixed> $diffPreview */
        $diffPreview = [];

        if ($this->dryRunCellInvoker !== null) {
            $ownerCell = (string) ($descriptor['owner_cell'] ?? 'ai');
            $operationId = (string) ($descriptor['operation_id'] ?? 'mcp.'.$toolName.'.dry_run');
            $dryRunHeaders = [
                'FlexCrm-Account-Id' => $scope->accountId,
                'FlexCrm-Company-Id' => $scope->companyId,
                'FlexCrm-Actor-Id' => $scope->actorId,
                'FlexCrm-Active-Role-Id' => $scope->activeRoleId,
                'FlexCrm-Policy-Epoch' => (string) $scope->policyEpoch,
                'FlexCrm-Host-Scope-Hash' => $scope->hostScopeHash,
                'FlexCrm-Caller-Cell' => 'ai',
                'FlexCrm-Dry-Run' => 'true',
                'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingBudgetMs,
            ];

            $dryRunData = ($this->dryRunCellInvoker)(
                $ownerCell,
                $operationId,
                $arguments,
                $dryRunHeaders,
                $remainingBudgetMs,
            );

            $entityId = is_string($dryRunData['entity_id'] ?? null) ? $dryRunData['entity_id'] : null;
            $expectedVersion = is_int($dryRunData['expected_entity_version'] ?? null)
                ? $dryRunData['expected_entity_version']
                : null;
            if (is_array($dryRunData['diff_preview'] ?? null)) {
                /** @var array<string, mixed> $preview */
                $preview = $dryRunData['diff_preview'];
                $diffPreview = $preview;
            }

            $at1Key = $this->computeAt1IdempotencyKey($scope, $toolName, $arguments, $entityId, $expectedVersion);
        }

        if ($this->confirmationGateCreator !== null) {
            $gateRecord = ($this->confirmationGateCreator)(
                $scope,
                $toolName,
                $arguments,
                $at1Key,
                $taintEscalated,
                $ttlSeconds,
                $dryRunData,
                $descriptor,
            );
        } elseif ($this->requireServerConfirmationGate) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_unavailable',
                detail: 'ConfirmationGate creator is not configured for strict 2-phase HITL execution.',
                httpStatusOverride: 503,
            );
        } else {
            $gateRecord = [
                'gate_id' => 'gate_'.substr(hash('sha256', $at1Key.'|'.$scope->hostScopeHash), 0, 24),
                'status' => 'awaiting_human_approval',
                'ttl_seconds' => $ttlSeconds,
                'payload_jcs_hash' => $at1Key,
            ];
        }

        $effectiveAt1Hash = is_string($gateRecord['payload_jcs_hash'] ?? null)
            ? $gateRecord['payload_jcs_hash']
            : $at1Key;

        return [
            'resultType' => 'input_required',
            'isError' => false,
            'ttlMs' => 0,
            'cacheScope' => 'none',
            'inputRequired' => [
                'kind' => 'confirmation_gate',
                'method' => 'elicitation/create',
                'gate_id' => $gateRecord['gate_id'] ?? '',
                'status' => 'awaiting_human_approval',
                'tool_name' => $toolName,
                'entity_id' => $entityId,
                'expected_entity_version' => $expectedVersion,
                'diff_preview' => $this->stripBoundaryKeysRecursive($diffPreview),
                'payload_jcs_hash' => $effectiveAt1Hash,
                'ttl_seconds' => $ttlSeconds,
                'four_eyes_required' => $fourEyes,
                'taint_escalated' => $taintEscalated,
            ],
            'structuredContent' => [
                'status' => 'awaiting_human_approval',
                'gate_id' => $gateRecord['gate_id'] ?? '',
                'entity_id' => $entityId,
                'expected_entity_version' => $expectedVersion,
                'diff_preview' => $this->stripBoundaryKeysRecursive($diffPreview),
                'payload_jcs_hash' => $effectiveAt1Hash,
                'ttl_seconds' => $ttlSeconds,
                'four_eyes_required' => $fourEyes,
                'taint_escalated' => $taintEscalated,
            ],
        ];
    }

    private function assertWireDeadlineBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }

        return $remainingMs;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function assertNoReverseSampling(array $response): void
    {
        $method = $response['method'] ?? $response['jsonrpc_method'] ?? null;
        if (is_string($method) && ($method === 'sampling' || str_starts_with(strtolower($method), 'sampling/'))) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.external_sampling_forbidden',
                detail: 'Reverse MCP sampling from federated iFina endpoint is strictly forbidden.',
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * Authoritative S11 ConfirmationGate verification on Phase 2 HITL commit.
     *
     * @param array<string, mixed> $descriptor
     */
    private function assertAuthoritativeConfirmationGateApproved(
        FlexMcpScopeContext $scope,
        string $toolName,
        array $descriptor,
        string $at1Key,
        string $approvalTicket,
        bool $taintEscalated,
    ): void {
        if ($this->confirmationGateReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_verifier_unavailable',
                detail: 'Authoritative ConfirmationGate reader/verifier is not configured (fail-closed S11).',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 503,
            );
        }

        $gate = ($this->confirmationGateReader)($scope, $approvalTicket);
        if (! is_array($gate) || ($gate['status'] ?? null) !== 'approved') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_not_approved',
                detail: sprintf('ConfirmationGate for "%s" is missing or not in approved status.', $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $gatePayloadHash = $gate['payload_jcs_hash'] ?? null;
        if (! is_string($gatePayloadHash) || ! hash_equals($at1Key, $gatePayloadHash)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_invalid',
                detail: 'ConfirmationGate payload_jcs_hash does not match canonical at1: hash.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        if (isset($gate['tool_name']) && is_string($gate['tool_name']) && $gate['tool_name'] !== $toolName) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_invalid',
                detail: 'ConfirmationGate tool_name does not match invoked MCP tool.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        if ((isset($gate['account_id']) && $gate['account_id'] !== $scope->accountId)
            || (isset($gate['company_id']) && $gate['company_id'] !== $scope->companyId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_scope_mismatch',
                detail: 'ConfirmationGate tenant/company binding does not match active FlexMcpScopeContext.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $nowUnix = $this->clockUnix !== null ? (int) ($this->clockUnix)() : time();
        $remainingTtl = $gate['remaining_ttl_seconds'] ?? null;
        $expiresAt = $gate['expires_at'] ?? null;
        $hasValidRemaining = is_int($remainingTtl) && $remainingTtl > 0;
        $hasValidExpiresAt = is_int($expiresAt) && $expiresAt > $nowUnix;
        if ((is_int($remainingTtl) && $remainingTtl <= 0)
            || (is_int($expiresAt) && $expiresAt <= $nowUnix)
            || (! $hasValidRemaining && ! $hasValidExpiresAt)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_expired',
                detail: 'ConfirmationGate approval ticket has expired or lacks positive TTL.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $policy = is_array($descriptor['confirmation_policy'] ?? null) ? $descriptor['confirmation_policy'] : [];
        $fourEyes = (bool) ($policy['four_eyes_required'] ?? false);
        if ($fourEyes || $taintEscalated) {
            $approverId = $gate['approver_id'] ?? null;
            if (! is_string($approverId) || $approverId === '' || $approverId === $scope->actorId) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.confirmation_gate_four_eyes_violation',
                    detail: 'Four-eyes HITL requires an approver_id strictly distinct from the invoking actorId.',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function sanitizeStringsRecursive(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            $cleanKey = is_string($key) ? trim($key, self::PHP86_SAFE_TRIM_MASK) : $key;
            if (is_string($value)) {
                $clean[$cleanKey] = trim($value, self::PHP86_SAFE_TRIM_MASK);
            } elseif (is_array($value)) {
                $clean[$cleanKey] = self::sanitizeStringsRecursive($value);
            } else {
                $clean[$cleanKey] = $value;
            }
        }

        return $clean;
    }

    /**
     * S11 recursive boundary field stripper on outbound `structuredContent`.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function stripBoundaryKeysRecursive(array $payload): array
    {
        $clean = [];
        $isList = array_is_list($payload);

        foreach ($payload as $key => $value) {
            if (! $isList && is_string($key)) {
                $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
                if (in_array($normalized, [
                    'tenantid',
                    'accountid',
                    'companyid',
                    'activecompanyid',
                    'actorid',
                    'actoruserid',
                    'activeroleid',
                    'hostscopehash',
                ], true)) {
                    continue;
                }
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $clean[$key] = $this->stripBoundaryKeysRecursive($nested);
            } else {
                $clean[$key] = $value;
            }
        }

        return $isList ? array_values($clean) : $clean;
    }

    /**
     * Recursively strips external Markdown image exfiltration from tool output when sanitizer is bound.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizeOutboundPayload(array $payload): array
    {
        if ($this->markdownOutputSanitizer === null) {
            return $payload;
        }

        $clean = [];
        $isList = array_is_list($payload);

        foreach ($payload as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = ($this->markdownOutputSanitizer)($value)['sanitized'];
            } elseif (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $clean[$key] = $this->sanitizeOutboundPayload($nested);
            } else {
                $clean[$key] = $value;
            }
        }

        return $isList ? array_values($clean) : $clean;
    }

    /**
     * Masks a payload via the bound 152-FZ `PiiMasker` and enforces `S04` `Tx0` afterwards.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function maskWithTx0Check(FlexMcpScopeContext $scope, array $payload, string $txViolationDetail): array
    {
        if ($this->piiMasker === null || $payload === []) {
            return $payload;
        }

        $maskedPayload = ($this->piiMasker)($payload, [
            'account_id' => $scope->accountId,
            'company_id' => $scope->companyId,
            'actor_id' => $scope->actorId,
        ]);

        if ($this->transactionLevelProbe !== null && ($this->transactionLevelProbe)() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'mcp.tx0_boundary_violation',
                detail: $txViolationDetail,
                httpStatusOverride: 500,
            );
        }

        return $maskedPayload['masked_request'];
    }

    /**
     * Resolves `[[PII:<CATEGORY>:<shortId>[:<case>]]]` tokens in native Wire arguments prior to internal dispatch.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function resolvePiiTokensRecursive(FlexMcpScopeContext $scope, array $arguments): array
    {
        if ($this->piiTokenResolver === null) {
            return $arguments;
        }

        $resolver = $this->piiTokenResolver;
        $resolveString = static function (string $value) use ($scope, $resolver): string {
            if (! str_contains($value, '[[PII:')) {
                return $value;
            }

            $resolved = preg_replace_callback(
                '/\[\[PII:(PERSON|PHONE|EMAIL|INN_FL|SNILS|PASSPORT_RF|CARD_PAN|ADDRESS):([a-z][a-z0-9_-]{1,19})(?::(nom|gen|dat|acc|ins|pre))?\]\]/',
                static function (array $match) use ($scope, $resolver): string {
                    $category = $match[1];
                    $shortId = $match[2];
                    $grammaticalCase = isset($match[3]) && $match[3] !== '' ? $match[3] : null;
                    $plaintext = $resolver($scope, $category, $shortId, $grammaticalCase);
                    if ($plaintext === null) {
                        throw new DomainProblem(
                            category: ProblemCategory::Authorization,
                            errorCode: 'ai.pii_token_unresolvable',
                            detail: sprintf('Cannot resolve 152-FZ PII token "%s" in active company scope.', $match[0]),
                            httpStatusOverride: 403,
                        );
                    }

                    return $plaintext;
                },
                $value,
            );

            return is_string($resolved) ? $resolved : $value;
        };

        $walk = static function (array $node) use (&$walk, $resolveString): array {
            $out = [];
            $isList = array_is_list($node);
            foreach ($node as $key => $val) {
                if (is_string($val)) {
                    $out[$key] = $resolveString($val);
                } elseif (is_array($val)) {
                    /** @var array<string, mixed> $nested */
                    $nested = $val;
                    $out[$key] = $walk($nested);
                } else {
                    $out[$key] = $val;
                }
            }

            return $isList ? array_values($out) : $out;
        };

        /** @var array<string, mixed> $resolvedArgs */
        $resolvedArgs = $walk($arguments);

        return $resolvedArgs;
    }
}
