<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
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
     * @param ?Closure(string, int=): (string|array<string, mixed>|null) $liveAifinaSchemaProvider
     *        Returns live remote `tools/list` descriptor from aiFina (original raw UTF-8 JSON bytes required for lock-anchored F01; array strictly for explicitly designated legacy tools)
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
     *        Mandatory FlexCRM deal ownership predicate `(FlexMcpScopeContext $scope, string $dealUuid): bool` for F01 (Step 7)
     * @param ?Closure(): int $monotonicClockNs
     *        Optional monotonic nanosecond clock source for elapsed deadline accounting across remote hops (`S03`)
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
        private ?Closure $monotonicClockNs = null,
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
     * @param ?Closure(string, int=): (string|array<string, mixed>|null) $liveAifinaSchemaProvider
     * @param ?Closure(FlexMcpScopeContext, string, string, ?string): ?string $piiTokenResolver
     * @param ?AifinaFederationResponseVerifier $aifinaFederationVerifier
     * @param ?Closure(FlexMcpScopeContext): ?string $aifinaTenantOrgResolver
     * @param ?Closure(FlexMcpScopeContext, string): bool $aifinaDealOwnershipChecker
     * @param ?Closure(): int $monotonicClockNs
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
        #[SensitiveParameter]
        ?string $proxymaHmacSecret = null,
        ?Closure $proxymaHmacSigner = null,
        ?AifinaFederationResponseVerifier $aifinaFederationVerifier = null,
        ?Closure $aifinaTenantOrgResolver = null,
        ?Closure $aifinaDealOwnershipChecker = null,
        ?Closure $monotonicClockNs = null,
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
            confirmationStatusQuery: $confirmationStatusQuery,
            dryRunCellInvoker: $dryRunCellInvoker,
            confirmationGateVerifier: $confirmationGateVerifier,
            requireServerConfirmationGate: true,
            taintPolicyEvaluator: $taintPolicyEvaluator,
            piiMasker: $piiMasker,
            markdownOutputSanitizer: $markdownOutputSanitizer,
            piiTokenResolver: $piiTokenResolver,
            aifinaFederationVerifier: $aifinaFederationVerifier,
            aifinaTenantOrgResolver: $aifinaTenantOrgResolver,
            aifinaDealOwnershipChecker: $aifinaDealOwnershipChecker,
            monotonicClockNs: $monotonicClockNs,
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
     * @param ?Closure(string, int=): (string|array<string, mixed>|null) $liveAifinaSchemaProvider
     * @param ?Closure(string, FlexMcpScopeContext, string): string $proxymaHmacSigner
     * @param ?Closure(): int $clockUnix
     * @param ?AifinaFederationResponseVerifier $aifinaFederationVerifier
     * @param ?Closure(FlexMcpScopeContext): ?string $aifinaTenantOrgResolver
     * @param ?Closure(FlexMcpScopeContext, string): bool $aifinaDealOwnershipChecker
     * @param ?Closure(): int $monotonicClockNs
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
        ?AifinaFederationResponseVerifier $aifinaFederationVerifier = null,
        ?Closure $aifinaTenantOrgResolver = null,
        ?Closure $aifinaDealOwnershipChecker = null,
        ?Closure $monotonicClockNs = null,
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
            aifinaFederationVerifier: $aifinaFederationVerifier,
            aifinaTenantOrgResolver: $aifinaTenantOrgResolver,
            aifinaDealOwnershipChecker: $aifinaDealOwnershipChecker,
            monotonicClockNs: $monotonicClockNs,
        );
    }

    /**
     * Extracts the single canonical RFC 8785 JCS text payload emitted by Step 8 of F01 verification
     * (strictly when `structuredContent` is absent and `content` contains exactly one `text` item).
     *
     * @param array<string, mixed> $result
     */
    #[\NoDiscard]
    public static function extractSingleCanonicalText(array $result): ?string
    {
        if (array_key_exists('structuredContent', $result)) {
            return null;
        }
        $content = $result['content'] ?? null;
        if (! is_array($content) || ! array_is_list($content) || count($content) !== 1) {
            return null;
        }
        $item = $content[0];
        if (! is_array($item) || ($item['type'] ?? null) !== 'text' || ! is_string($item['text'] ?? null)) {
            return null;
        }

        return $item['text'];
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

        $entryClockNs = $this->readMonotonicNs();

        // S04: Zero-TX assertion before any remote Wire / Proxyma I/O
        $this->assertZeroTransactionLevel(
            'S04 Violation: WireOperationMcpExecutor must run outside any PostgreSQL transaction (transactionLevel === 0).',
        );

        // Live {authz:<account_id>} epoch check
        $earlyF01TimeoutToolName = $this->resolveF01TimeoutClassificationToolName($toolName, [], $rawArguments);
        if ($earlyF01TimeoutToolName !== null) {
            $this->runF01PreparationCallback(
                function () use ($scope): void {
                    $this->catalog->assertLiveScopeFresh($scope);
                },
                $earlyF01TimeoutToolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
            );
        } else {
            $this->catalog->assertLiveScopeFresh($scope);
        }

        // 5D Narrowing authorization (D1..D4)
        $descriptor = $this->catalog->authorizeToolCall($scope, $toolName);

        // W9 / S11 recursive boundary & zero-float check on raw arguments
        DynamicToolsetCatalog::assertBoundaryFreeRecursive($rawArguments, '$');

        // S03 monotonic WireDeadlineBudget >= 201ms (route F01 deadline exhaustion through ReadOnly -> Unknown)
        $f01TimeoutToolName = $this->resolveF01TimeoutClassificationToolName($toolName, $descriptor, $rawArguments);
        $remainingBudgetMs = $this->computeRemainingBudgetMs(
            $deadlineMonotonicNs,
            $nowMonotonicNs,
            $entryClockNs,
            $f01TimeoutToolName !== null,
            $f01TimeoutToolName ?? $toolName,
        );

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
                $entryClockNs,
                $delegationDepth,
            );
        }

        // Confused-Deputy Taint Gate & 2-phase HITL ConfirmationGate (`at1:` JCS)
        $riskMode = (string) ($descriptor['risk_mode'] ?? 'read');
        $taintCategory = (string) ($descriptor['taint_category'] ?? 'safe_internal');
        if ($this->taintPolicyEvaluator !== null) {
            $taintPolicyEvaluator = $this->taintPolicyEvaluator;
            $taintDecision = $f01TimeoutToolName !== null
                ? $this->runF01PreparationCallback(
                    static fn (): array => $taintPolicyEvaluator($scope->runTaintLevel, $riskMode, $taintCategory),
                    $f01TimeoutToolName,
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                )
                : $taintPolicyEvaluator($scope->runTaintLevel, $riskMode, $taintCategory);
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
            $outboundArguments = $f01TimeoutToolName !== null
                ? $this->runF01PreparationCallback(
                    fn (): array => $this->maskWithTx0Check(
                        $scope,
                        $outboundArguments,
                        'S04 Violation: PiiMasker left an open tenant transaction before external federated MCP egress.',
                    ),
                    $f01TimeoutToolName,
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                )
                : $this->maskWithTx0Check(
                    $scope,
                    $outboundArguments,
                    'S04 Violation: PiiMasker left an open tenant transaction before external federated MCP egress.',
                );

            return $this->executeAifinaProxy(
                $scope,
                $descriptor,
                $outboundArguments,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                $requiresHitl ? $at1Key : null,
            );
        }

        // For internal native Wire operations, preserve unmasked args (matching at1: JCS gate)
        // and resolve any [[PII:...]] tokens originating from a masked LLM turn before Wire invocation.
        if ($this->piiTokenResolver !== null) {
            $outboundArguments = $this->resolvePiiTokensRecursive($scope, $outboundArguments);
        }

        $this->assertZeroTransactionLevel(
            'S04 Violation: WireOperationMcpExecutor must run outside any PostgreSQL transaction before Wire RPC egress (transactionLevel === 0).',
        );
        $remainingBudgetMs = $this->computeRemainingBudgetMs($deadlineMonotonicNs, $nowMonotonicNs, $entryClockNs);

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
     * (authoritative `fullDescriptorSha256` covering `outputSchema` and `_meta`) for mandatory/locked tools,
     * requiring original raw UTF-8 JSON bytes (`S02` duplicate-key enforcement prior to decoding),
     * or against legacy 3-field `schema_sha256` strictly for explicitly designated legacy tools
     * (`Tool Poisoning / Rug-Pull` defense).
     *
     * @param array<string, mixed> $pinnedDescriptor
     */
    public function assertFederatedSchemaPinValid(array $pinnedDescriptor, mixed $liveRemoteDescriptor): void
    {
        $expectedName = (string) ($pinnedDescriptor['name'] ?? '');
        $verifier = $this->resolveAifinaFederationVerifier();
        if ($this->isMandatoryFederatedLockTool($expectedName, $pinnedDescriptor) || $verifier->hasLockedTool($expectedName)) {
            $this->assertMandatoryLockEntryConsistent($verifier, $expectedName);
            if (! is_string($liveRemoteDescriptor)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_raw_descriptor_bytes_required',
                    detail: sprintf(
                        'Fail-closed (S02): mandatory lock-anchored federated tool "%s" requires original raw UTF-8 JSON descriptor bytes; previously decoded arrays or objects are forbidden.',
                        $expectedName,
                    ),
                    context: ['tool_name' => $expectedName],
                    httpStatusOverride: 403,
                );
            }
            $verifier->verifyLiveDescriptorAgainstLock($expectedName, $liveRemoteDescriptor);

            return;
        }

        if (! $this->isExplicitLegacyAifinaTool($expectedName)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_not_locked',
                detail: sprintf(
                    'Fail-closed: federated MCP tool "%s" is neither anchored in local aifina.lock.json nor an explicitly designated legacy tool.',
                    $expectedName,
                ),
                context: ['tool_name' => $expectedName],
                httpStatusOverride: 403,
            );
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
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $entryClockNs,
        ?string $at1Ticket,
    ): array {
        $toolName = (string) $descriptor['name'];
        $verifier = $this->resolveAifinaFederationVerifier();
        $isMandatoryFederated = $this->isMandatoryFederatedLockTool($toolName, $descriptor);

        // Select mandatory F01 strict verification by explicit registered identity (never fall back to legacy 3-field!)
        if ($isMandatoryFederated || $verifier->hasLockedTool($toolName)) {
            $this->assertMandatoryLockEntryConsistent($verifier, $toolName);
            $isLockAnchored = true;
        } elseif ($this->isExplicitLegacyAifinaTool($toolName)) {
            $isLockAnchored = false;
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_not_locked',
                detail: sprintf(
                    'Fail-closed: federated MCP tool "%s" is neither anchored in local aifina.lock.json nor an explicitly designated legacy tool.',
                    $toolName,
                ),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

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
        /** @var ?Closure(FlexMcpScopeContext): ?string $tenantOrgResolver */
        $tenantOrgResolver = null;
        /** @var ?Closure(FlexMcpScopeContext, string): bool $dealOwnershipChecker */
        $dealOwnershipChecker = null;
        if ($isLockAnchored) {
            if (trim($scope->companyId) === '' || trim($scope->activeRoleId) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'mcp.scope_context_mismatch',
                    detail: 'Fail-closed (S08/S11): F01 execution requires non-empty verified companyId and activeRoleId in FlexMcpScopeContext.',
                    httpStatusOverride: 403,
                );
            }

            if (array_key_exists('counterparty_ref', $arguments)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_counterparty_ref_forbidden',
                    detail: 'Fail-closed: F01 requires dealUuid and forbids legacy counterparty_ref substitution.',
                    httpStatusOverride: 422,
                );
            }

            // M4: Enforce closed F01 input schema (`additionalProperties: false`) before ownership, descriptor, or proxy calls.
            $allowedInputKeys = is_array($descriptor['input_schema']['properties'] ?? null)
                ? array_keys($descriptor['input_schema']['properties'])
                : ['dealUuid'];
            $unexpectedKeys = [];
            foreach (array_keys($arguments) as $argKey) {
                if (! in_array($argKey, $allowedInputKeys, true)) {
                    $unexpectedKeys[] = (string) $argKey;
                }
            }
            if ($unexpectedKeys !== []) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_unexpected_input_property',
                    detail: sprintf(
                        'Fail-closed: F01 input schema declares additionalProperties=false and rejects undeclared properties (%s).',
                        implode(', ', $unexpectedKeys),
                    ),
                    context: [
                        'tool_name' => $toolName,
                        'unexpected_properties' => $unexpectedKeys,
                    ],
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
            if ($toolName === AifinaFederationResponseVerifier::F01_REMOTE_NAME) {
                $arguments = ['dealUuid' => $expectedDealUuid];
            }

            if ($this->aifinaTenantOrgResolver === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.f01_tenant_org_resolver_unavailable',
                    detail: 'Fail-closed: aiFina tenant orgId resolver is not configured for F01 Step 7 ownership verification.',
                    httpStatusOverride: 503,
                );
            }
            $tenantOrgResolver = $this->aifinaTenantOrgResolver;
            $resolvedOrgId = $this->runF01PreparationCallback(
                static fn (): mixed => $tenantOrgResolver($scope),
                $toolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                wrapGenericAsUnavailableCode: 'aifina.f01_ownership_verification_unavailable',
            );
            if (! is_string($resolvedOrgId)
                || preg_match('/\Aorg_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $resolvedOrgId) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'aifina.f01_tenant_org_unbound',
                    detail: 'Fail-closed: active FlexCRM company is not bound to an authoritative aiFina orgId.',
                    httpStatusOverride: 403,
                );
            }
            $expectedOrgId = $resolvedOrgId;

            if ($this->aifinaDealOwnershipChecker === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.f01_deal_ownership_checker_unavailable',
                    detail: 'Fail-closed: authoritative FlexCRM deal ownership checker is not configured for F01 Step 7 verification.',
                    httpStatusOverride: 503,
                );
            }
            $dealOwnershipChecker = $this->aifinaDealOwnershipChecker;
            $preEgressOwned = $this->runF01PreparationCallback(
                static fn (): mixed => $dealOwnershipChecker($scope, $expectedDealUuid),
                $toolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                wrapGenericAsUnavailableCode: 'aifina.f01_ownership_verification_unavailable',
            );
            if ($preEgressOwned !== true) {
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

        // M5 (S04): Reassert zero transaction depth immediately before live descriptor acquisition (after ownership callbacks).
        $this->assertZeroTransactionLevel(
            'S04 Violation: Ownership/scope resolution left an open tenant transaction before live aiFina descriptor fetch (transactionLevel === 0).',
        );

        // M3 (S03): Recalculate remaining budget from executor entry immediately before live descriptor acquisition.
        $remainingBudgetMs = $this->computeRemainingBudgetMs(
            $deadlineMonotonicNs,
            $nowMonotonicNs,
            $entryClockNs,
            $isLockAnchored,
            $toolName,
        );

        try {
            $liveRemote = ($this->liveAifinaSchemaProvider)($toolName, $remainingBudgetMs);
        } catch (DomainProblem $problem) {
            if ($isLockAnchored) {
                if (self::hasTimeoutCauseInChain($problem)) {
                    $this->throwF01ReadOnlyTimeoutUnknown($toolName, $problem);
                }
                $this->assertAbsoluteDeadlineNotExpired(
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                    true,
                    $toolName,
                    $problem,
                );
            }

            throw $problem;
        } catch (Throwable $exception) {
            if ($isLockAnchored) {
                $this->assertAbsoluteDeadlineNotExpired(
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                    true,
                    $toolName,
                    $exception,
                );
                $this->throwClassifiedF01TransportFailure($toolName, $exception);
            }

            throw $exception;
        }

        if ($isLockAnchored) {
            // M2 (S03): Enforce absolute deadline expiry immediately after descriptor acquisition,
            // including when the provider returns null after exhausting the deadline.
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
            );
        }

        if ($liveRemote === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.aifina_descriptor_unavailable',
                detail: sprintf('Live iFina remote descriptor for "%s" is unavailable.', $toolName),
                httpStatusOverride: 503,
            );
        }

        // M3 (S03): Account for elapsed descriptor acquisition time before verification and token issuance.
        $remainingBudgetMs = $this->computeRemainingBudgetMs(
            $deadlineMonotonicNs,
            $nowMonotonicNs,
            $entryClockNs,
            $isLockAnchored,
            $toolName,
        );

        // Verify live tools/list descriptor against local aifina.lock.json (fullDescriptorSha256 over raw JSON bytes) or legacy 3-field pin BEFORE proxying
        $this->assertFederatedSchemaPinValid($descriptor, $liveRemote);

        // M1 (S04): Reassert zero transaction depth before invoking Redis-backed live scope freshness readers.
        $this->assertZeroTransactionLevel(
            'S04 Violation: Live aiFina descriptor provider left an open tenant transaction before live scope revalidation (transactionLevel === 0).',
        );

        // B1: Revalidate live {authz:<account_id>} epochs and entitlement snapshot after descriptor verification
        // and before issuing the scoped RFC 8707 audience token (blocks Proxyma egress on revoked seat/epoch).
        if ($isLockAnchored) {
            $this->runF01PreparationCallback(
                function () use ($scope): void {
                    $this->catalog->assertLiveScopeFresh($scope);
                },
                $toolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
            );
            $this->assertZeroTransactionLevel(
                'S04 Violation: Pre-token live scope freshness check left an open tenant transaction before RFC 8707 token issuance (transactionLevel === 0).',
            );
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
            );
        } else {
            $this->catalog->assertLiveScopeFresh($scope);
            $this->assertZeroTransactionLevel(
                'S04 Violation: Pre-token live scope freshness check left an open tenant transaction before RFC 8707 token issuance (transactionLevel === 0).',
            );
        }

        // Issue fresh scoped RFC 8707 audience token for iFina (`0` token passthrough; fail-closed)
        if ($this->rfc8707AudienceTokenIssuer === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.aifina_audience_token_issuer_unavailable',
                detail: 'RFC 8707 sibling audience token issuer is not configured for iFina proxy (fail-closed S11).',
                httpStatusOverride: 503,
            );
        }

        $tokenIssuer = $this->rfc8707AudienceTokenIssuer;
        $rfc8707Token = $isLockAnchored
            ? $this->runF01PreparationCallback(
                static fn (): string => $tokenIssuer($scope, self::AIFINA_OAUTH_AUDIENCE, self::AIFINA_MCP_RESOURCE),
                $toolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
            )
            : $tokenIssuer($scope, self::AIFINA_OAUTH_AUDIENCE, self::AIFINA_MCP_RESOURCE);
        if ($isLockAnchored) {
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
            );
        }
        if ($rfc8707Token === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'ai.aifina_audience_token_failed',
                detail: 'Failed to issue scoped RFC 8707 audience token for iFina proxy.',
                httpStatusOverride: 401,
            );
        }

        // M3 (S03): Account for descriptor verification + audience-token issuance before HMAC signing.
        $remainingBudgetMs = $this->computeRemainingBudgetMs(
            $deadlineMonotonicNs,
            $nowMonotonicNs,
            $entryClockNs,
            $isLockAnchored,
            $toolName,
        );

        $canonicalArgsJson = $this->jcs->canonicalizeValue($arguments, true);
        $hmacPreimage = implode('|', [$scope->accountId, $scope->companyId, $toolName, $canonicalArgsJson]);
        if ($this->proxymaHmacSigner !== null) {
            $hmacSigner = $this->proxymaHmacSigner;
            $hmacSignature = $isLockAnchored
                ? $this->runF01PreparationCallback(
                    static fn (): string => (string) $hmacSigner($hmacPreimage, $scope, $toolName),
                    $toolName,
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                )
                : (string) $hmacSigner($hmacPreimage, $scope, $toolName);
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

        if ($isLockAnchored) {
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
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

        if ($this->proxymaAifinaInvoker === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.proxyma_aifina_unavailable',
                detail: 'Proxyma mTLS/HMAC transport for iFina is not bound.',
                httpStatusOverride: 503,
            );
        }

        // M5 (S04): Reassert zero transaction depth immediately before Proxyma remote egress.
        $this->assertZeroTransactionLevel(
            'S04 Violation: Pre-egress callback left an open tenant transaction before Proxyma aiFina invocation (transactionLevel === 0).',
        );

        // M3 (S03): Recalculate remaining budget from executor entry immediately before Proxyma remote egress (after token issuance + signing).
        $remainingBudgetMs = $this->computeRemainingBudgetMs(
            $deadlineMonotonicNs,
            $nowMonotonicNs,
            $entryClockNs,
            $isLockAnchored,
            $toolName,
        );
        $timeoutMs = min($remainingBudgetMs, self::MAX_PROXYMA_TIMEOUT_MS);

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

        try {
            $remoteResponse = ($this->proxymaAifinaInvoker)($proxyEnvelope);
        } catch (DomainProblem $problem) {
            if ($isLockAnchored) {
                if (self::hasTimeoutCauseInChain($problem)) {
                    $this->throwF01ReadOnlyTimeoutUnknown($toolName, $problem);
                }
                $this->assertAbsoluteDeadlineNotExpired(
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                    true,
                    $toolName,
                    $problem,
                );
            }

            throw $problem;
        } catch (Throwable $exception) {
            if ($isLockAnchored) {
                $this->assertAbsoluteDeadlineNotExpired(
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                    true,
                    $toolName,
                    $exception,
                );
                $this->throwClassifiedF01TransportFailure($toolName, $exception);
            }

            throw $exception;
        }

        if ($isLockAnchored) {
            // M2 (S03): Enforce absolute deadline expiry immediately after Proxyma returns
            // (201ms minimum applies to starting a remote hop; absolute expiry governs accepting a completed response).
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
            );

            if (array_key_exists('timed_out', $remoteResponse)) {
                if (! is_bool($remoteResponse['timed_out'])) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'aifina.f01_invalid_transport_metadata',
                        detail: 'Fail-closed: F01 transport timed_out flag must be a boolean.',
                        context: ['tool_name' => $toolName],
                        httpStatusOverride: 502,
                    );
                }
                if ($remoteResponse['timed_out'] === true) {
                    $this->throwF01ReadOnlyTimeoutUnknown($toolName);
                }
            }

            // B2: Require authoritative integer HTTP status (never default missing/string status to 200).
            $httpStatus = $this->extractAuthoritativeHttpStatus($remoteResponse, $toolName);

            // B2: Require original raw UTF-8 response bytes (never re-encode decoded arrays).
            $rawJsonBody = $this->extractAuthoritativeRawResponseBody($remoteResponse, $httpStatus, $toolName);

            // Steps 0..8: strict fail-closed verification returning strictly ONE canonical JCS(structuredContent) string.
            // B1 (Step 7): Re-consult authoritative tenant orgId resolver and deal ownership checker
            // against the verified scope and returned identifiers before releasing the settlement.
            $canonicalJcsJson = $verifier->verifyRawResponse(
                remoteToolName: $toolName,
                rawJsonBody: $rawJsonBody,
                expectedOrgId: $expectedOrgId,
                expectedDealUuid: $expectedDealUuid,
                httpStatus: $httpStatus,
                tenantDealOwnershipVerifier: function (string $orgId, string $dealUuid) use (
                    $scope,
                    $expectedOrgId,
                    $expectedDealUuid,
                    $tenantOrgResolver,
                    $dealOwnershipChecker,
                    $toolName,
                    $deadlineMonotonicNs,
                    $nowMonotonicNs,
                    $entryClockNs,
                ): bool {
                    if ($tenantOrgResolver === null
                        || $dealOwnershipChecker === null
                        || ! hash_equals($expectedOrgId, $orgId)
                        || ! hash_equals($expectedDealUuid, $dealUuid)) {
                        return false;
                    }

                    $currentOrgId = $this->runF01PreparationCallback(
                        static fn (): mixed => $tenantOrgResolver($scope),
                        $toolName,
                        $deadlineMonotonicNs,
                        $nowMonotonicNs,
                        $entryClockNs,
                        wrapGenericAsUnavailableCode: 'aifina.f01_ownership_verification_unavailable',
                    );
                    if (! is_string($currentOrgId)
                        || preg_match('/\Aorg_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $currentOrgId) !== 1
                        || ! hash_equals($currentOrgId, $orgId)) {
                        return false;
                    }

                    $stillOwned = $this->runF01PreparationCallback(
                        static fn (): mixed => $dealOwnershipChecker($scope, $dealUuid),
                        $toolName,
                        $deadlineMonotonicNs,
                        $nowMonotonicNs,
                        $entryClockNs,
                        wrapGenericAsUnavailableCode: 'aifina.f01_ownership_verification_unavailable',
                    );

                    return $stillOwned === true;
                },
            );

            // M1 (S04): Reassert zero transaction depth after Step 7 authoritative ownership callbacks
            // before invoking Redis-backed live scope freshness readers.
            $this->assertZeroTransactionLevel(
                'S04 Violation: Step 7 ownership verification left an open tenant transaction before live scope revalidation (transactionLevel === 0).',
            );

            // B1: Revalidate live {authz:<account_id>} epochs and entitlement snapshot after Step 7 ownership verification
            // and before releasing the canonical settlement payload (blocks release after in-flight seat/epoch revocation).
            $this->runF01PreparationCallback(
                function () use ($scope): void {
                    $this->catalog->assertLiveScopeFresh($scope);
                },
                $toolName,
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
            );

            // S04: Ensure Step 7 authoritative ownership and live scope revalidation callbacks did not leave an open transaction.
            $this->assertZeroTransactionLevel(
                'S04 Violation: Step 7 ownership/scope verification left an open tenant transaction before releasing F01 result (transactionLevel === 0).',
            );

            // M2 (S03): Re-verify absolute deadline expiry immediately before releasing the verified result.
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $nowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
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
     * @param array<string, mixed> $rawArguments
     */
    private function resolveF01TimeoutClassificationToolName(
        string $toolName,
        array $descriptor,
        array $rawArguments,
    ): ?string {
        if ($this->isLockAnchoredFederatedTool($toolName, $descriptor)) {
            return $toolName;
        }

        if ($toolName === 'mcp_invoke_tool') {
            $delegatedTarget = $rawArguments['tool_name'] ?? null;
            if (is_string($delegatedTarget) && $delegatedTarget !== '' && $this->isLockAnchoredFederatedTool($delegatedTarget)) {
                return $delegatedTarget;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function isLockAnchoredFederatedTool(string $toolName, array $descriptor = []): bool
    {
        if ($this->isMandatoryFederatedLockTool($toolName, $descriptor)) {
            return true;
        }

        if (($descriptor['owner_cell'] ?? '') !== 'federated' && ! str_starts_with($toolName, 'aifina_')) {
            return false;
        }

        return $this->resolveAifinaFederationVerifier()->hasLockedTool($toolName);
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function isMandatoryFederatedLockTool(string $toolName, array $descriptor = []): bool
    {
        if (AifinaFederationResponseVerifier::isMandatoryFederatedTool($toolName)) {
            return true;
        }
        if (isset(CanonicalToolRegistry::AIFINA_FEDERATION_TOOL_NAME_MAP[$toolName])) {
            return true;
        }
        $operationId = $descriptor['operation_id'] ?? null;

        return is_string($operationId) && str_starts_with($operationId, 'aifina.federation.');
    }

    private function isExplicitLegacyAifinaTool(string $toolName): bool
    {
        return in_array($toolName, CanonicalToolRegistry::LEGACY_AIFINA_PROXY_TOOLS, true);
    }

    private function assertMandatoryLockEntryConsistent(AifinaFederationResponseVerifier $verifier, string $toolName): void
    {
        $lockEntry = $verifier->lockedTool($toolName);
        if (! $lockEntry instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_not_locked',
                detail: sprintf(
                    'Fail-closed: mandatory federated tool "%s" is missing from local aifina.lock.json (legacy fallback forbidden).',
                    $toolName,
                ),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $expectedLogical = CanonicalToolRegistry::resolveAifinaLogicalName($toolName);
        if ($expectedLogical !== null && ($lockEntry->logical_name ?? null) !== $expectedLogical) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: sprintf(
                    'Fail-closed: local aifina.lock.json logical_name mismatch for mandatory federated tool "%s".',
                    $toolName,
                ),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 503,
            );
        }
    }

    /**
     * @param array<string, mixed> $remoteResponse
     */
    private function extractAuthoritativeHttpStatus(array $remoteResponse, string $toolName): int
    {
        $hasHttpStatus = array_key_exists('http_status', $remoteResponse);
        $hasStatus = array_key_exists('status', $remoteResponse);

        if (! $hasHttpStatus && ! $hasStatus) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: 'Fail-closed: F01 transport response is missing authoritative integer http_status (never default to 200).',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        if ($hasHttpStatus && ! is_int($remoteResponse['http_status'])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: 'Fail-closed: F01 transport http_status must be an integer (never coerce string or non-int status).',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        if ($hasStatus && ! is_int($remoteResponse['status'])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: 'Fail-closed: F01 transport status must be an integer.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        if ($hasHttpStatus && $hasStatus && $remoteResponse['http_status'] !== $remoteResponse['status']) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: 'Fail-closed: conflicting http_status and status values in F01 transport response.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        $httpStatus = $hasHttpStatus ? $remoteResponse['http_status'] : $remoteResponse['status'];
        if ($httpStatus < 100 || $httpStatus > 599) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: sprintf('Fail-closed: F01 transport http_status %d is outside valid HTTP range [100, 599].', $httpStatus),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        return $httpStatus;
    }

    /**
     * @param array<string, mixed> $remoteResponse
     */
    private function extractAuthoritativeRawResponseBody(array $remoteResponse, int $httpStatus, string $toolName): string
    {
        $hasRawBody = array_key_exists('raw_body', $remoteResponse);
        $hasRawJson = array_key_exists('raw_json', $remoteResponse);

        if ($hasRawBody && ! is_string($remoteResponse['raw_body'])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_raw_response_bytes_required',
                detail: 'Fail-closed: F01 transport raw_body must be a raw UTF-8 JSON string.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        if ($hasRawJson && ! is_string($remoteResponse['raw_json'])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_raw_response_bytes_required',
                detail: 'Fail-closed: F01 transport raw_json must be a raw UTF-8 JSON string.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        if ($hasRawBody && $hasRawJson && $remoteResponse['raw_body'] !== $remoteResponse['raw_json']) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_transport_metadata',
                detail: 'Fail-closed: conflicting raw_body and raw_json in F01 transport response.',
                context: ['tool_name' => $toolName],
                httpStatusOverride: 502,
            );
        }

        $rawJsonBody = $hasRawBody
            ? $remoteResponse['raw_body']
            : ($hasRawJson ? $remoteResponse['raw_json'] : null);

        if ($rawJsonBody === null) {
            if ($httpStatus >= 200 && $httpStatus < 300) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_raw_response_bytes_required',
                    detail: 'Fail-closed: F01 requires original raw response bytes (raw_body/raw_json); decoded-array fallback is forbidden.',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 502,
                );
            }

            return '';
        }

        return $rawJsonBody;
    }

    private function throwF01ReadOnlyTimeoutUnknown(string $toolName, ?Throwable $previous = null): never
    {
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
            previous: $previous,
        );
    }

    private function throwClassifiedF01TransportFailure(string $toolName, Throwable $exception): never
    {
        if (self::isTimeoutLikeThrowable($exception)) {
            $this->throwF01ReadOnlyTimeoutUnknown($toolName, $exception);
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

    private static function hasTimeoutCauseInChain(DomainProblem $problem): bool
    {
        $cursor = $problem;
        while ($cursor !== null) {
            if ($cursor instanceof DomainProblem) {
                if ($cursor->category === ProblemCategory::Timeout) {
                    return true;
                }
            } elseif (self::isTimeoutLikeThrowable($cursor)) {
                return true;
            }

            $cursor = $cursor->getPrevious();
        }

        return false;
    }

    private static function isTimeoutLikeThrowable(Throwable $exception): bool
    {
        $cursor = $exception;
        while ($cursor !== null) {
            if ($cursor instanceof DomainProblem && $cursor->category === ProblemCategory::Timeout) {
                return true;
            }
            $msg = strtolower($cursor->getMessage());
            if (str_contains($msg, 'timeout')
                || str_contains($msg, 'timed out')
                || str_contains($msg, 'deadline exceeded')
                || str_contains($msg, 'deadline expired')
                || str_contains($msg, 'etimedout')
                || str_contains($msg, 'curl error 28')) {
                return true;
            }
            $cursor = $cursor->getPrevious();
        }

        return false;
    }

    /**
     * Executes an F01 preparation or Step 7 ownership callback with consistent S03/F01 timeout
     * normalization (`ReadOnly -> Unknown`, 504, `retryable: true`) while preserving genuine
     * non-timeout failures when the absolute deadline remains valid.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function runF01PreparationCallback(
        Closure $callback,
        string $toolName,
        int $deadlineMonotonicNs,
        int $initialNowMonotonicNs,
        int $entryClockNs,
        ?string $wrapGenericAsUnavailableCode = null,
    ): mixed {
        try {
            $result = $callback();
        } catch (DomainProblem $problem) {
            if (self::hasTimeoutCauseInChain($problem)) {
                $this->throwF01ReadOnlyTimeoutUnknown($toolName, $problem);
            }

            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $initialNowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
                $problem,
            );

            throw $problem;
        } catch (Throwable $exception) {
            $this->assertAbsoluteDeadlineNotExpired(
                $deadlineMonotonicNs,
                $initialNowMonotonicNs,
                $entryClockNs,
                true,
                $toolName,
                $exception,
            );

            if (self::isTimeoutLikeThrowable($exception)) {
                $this->throwF01ReadOnlyTimeoutUnknown($toolName, $exception);
            }

            if ($wrapGenericAsUnavailableCode !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: $wrapGenericAsUnavailableCode,
                    detail: sprintf(
                        'Fail-closed: authoritative F01 verification dependency failed (%s); never substitute zero debt.',
                        $exception->getMessage(),
                    ),
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 503,
                    previous: $exception,
                );
            }

            throw $exception;
        }

        $this->assertAbsoluteDeadlineNotExpired(
            $deadlineMonotonicNs,
            $initialNowMonotonicNs,
            $entryClockNs,
            true,
            $toolName,
        );

        return $result;
    }

    private function readMonotonicNs(): int
    {
        return $this->monotonicClockNs !== null ? (int) ($this->monotonicClockNs)() : (int) hrtime(true);
    }

    private function computeRemainingBudgetMs(
        int $deadlineMonotonicNs,
        int $initialNowMonotonicNs,
        int $entryClockNs,
        bool $classifyAsF01ReadOnlyTimeout = false,
        string $toolName = '',
    ): int {
        $elapsedNs = max(0, $this->readMonotonicNs() - $entryClockNs);
        $effectiveNowNs = $initialNowMonotonicNs + $elapsedNs;

        try {
            return $this->assertWireDeadlineBudget($deadlineMonotonicNs, $effectiveNowNs);
        } catch (DomainProblem $problem) {
            if ($classifyAsF01ReadOnlyTimeout) {
                $this->throwF01ReadOnlyTimeoutUnknown($toolName, $problem);
            }

            throw $problem;
        }
    }

    private function assertAbsoluteDeadlineNotExpired(
        int $deadlineMonotonicNs,
        int $initialNowMonotonicNs,
        int $entryClockNs,
        bool $classifyAsF01ReadOnlyTimeout = false,
        string $toolName = '',
        ?Throwable $previous = null,
    ): void {
        $elapsedNs = max(0, $this->readMonotonicNs() - $entryClockNs);
        $effectiveNowNs = $initialNowMonotonicNs + $elapsedNs;

        if ($effectiveNowNs >= $deadlineMonotonicNs) {
            $problem = new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: 'Absolute monotonic WireDeadlineBudget expired before response completion (S03).',
                httpStatusOverride: 504,
                previous: $previous,
            );
            if ($classifyAsF01ReadOnlyTimeout) {
                $this->throwF01ReadOnlyTimeoutUnknown($toolName, $previous ?? $problem);
            }

            throw $problem;
        }
    }

    private function assertZeroTransactionLevel(string $detail): void
    {
        if ($this->transactionLevelProbe !== null && ($this->transactionLevelProbe)() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'mcp.tx0_boundary_violation',
                detail: $detail,
                httpStatusOverride: 500,
            );
        }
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
        int $entryClockNs,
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

        $elapsedNs = max(0, $this->readMonotonicNs() - $entryClockNs);

        return $this->execute(
            scope: $scope,
            toolName: $targetTool,
            rawArguments: $decodedArgs,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs + $elapsedNs,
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

        $this->assertZeroTransactionLevel($txViolationDetail);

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
