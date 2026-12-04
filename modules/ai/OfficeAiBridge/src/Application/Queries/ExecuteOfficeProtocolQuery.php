<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application\Queries;

use AgenToolsPlatform\Laravel\Plugins\Phase;
use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;
use FlexCrm\Modules\OfficeAiBridge\Application\Services\ProjectOfficeStream;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\VaulterAiWireClient;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class ExecuteOfficeProtocolMcpInput
{
    public function __construct(
        public string $action,
        public string $runId,
        public string $sessionId,
        public string $documentId,
        public string $argumentsJson = '{}',
        public ?string $approvalTicket = null,
        public ?string $gateId = null,
    ) {}
}

final readonly class ExecuteOfficeProtocolInput
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public string $action,
        public string $runId,
        public string $sessionId,
        public string $documentId,
        public string $hostScopeHash,
        public array $arguments = [],
        public ?string $approvalTicket = null,
        public ?string $gateId = null,
        public ?string $rawArgumentsJson = null,
    ) {}
}

final readonly class ExecuteOfficeProtocolOutput
{
    /**
     * @param array<string, mixed> $result
     */
    public function __construct(
        public string $action,
        public string $status,
        public array $result,
        public ?string $taintLevel = null,
        public ?string $spotlightingPhase = null,
        public ?string $gateId = null,
    ) {}
}

#[Operation(
    id: 'office_ai.protocol.execute',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Execute Office Protocol v1 under 4 runtime barriers, v_ai_run_delegations (TTL<=900s), and strict v_document_suggestions',
)]
#[ExposeMcp(
    name: 'office_protocol',
    description: 'Execute Office Protocol v1 operations (search, read, describe, prepare, commit) with 4 runtime barriers.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[ExposeWire(
    path: '/internal/v1/office-ai/protocol/execute',
    allowedCallers: ['ai'],
    mutation: false,
)]
#[RequiresEntitlement(featureKey: 'office_ai.core.enabled', appSlot: 'plan:base')]
#[RequiresPermission('office_ai.session.use')]
final readonly class ExecuteOfficeProtocolQuery
{
    /** @var list<string> */
    public const array ALLOWED_ACTIONS = [
        'office.search',
        'office.read',
        'office.describe',
        'office.prepare',
        'office.commit',
    ];

    public const int MAX_DELEGATION_TTL_SECONDS = 900;
    public const string TAINT_INTERNAL_TEXT = 'UNTRUSTED_INTERNAL_TEXT';

    /**
     * @param Closure(string, string, OperationContext): bool $entitlementAndSeatChecker
     *        Verifies `feature:office_ai` + personal `AppSeat` `(string $accountId, string $actorId, OperationContext $ctx): bool`.
     * @param Closure(string, string): bool $redisKillSwitchProbe
     *        Returns `true` if tenant/run Redis kill-switch is active `(string $accountId, string $runId): bool`.
     * @param Closure(string, string): ?array{
     *   run_id: string,
     *   host_scope_hash: string,
     *   policy_epoch_at_issue: int,
     *   created_at_unix: int,
     *   expires_at_unix: int,
     *   revoked_at_unix: ?int,
     *   uses_count: int,
     *   max_uses: int
     * } $delegationLoader
     *        Loads active `ai.v_ai_run_delegations` record `(string $companyId, string $runId)`.
     * @param Closure(string, string, string, string): void $controLlmCasGuard
     *        Executes `ControLLM` CAS metering reservation `(string $accountId, string $companyId, string $runId, string $action)`.
     * @param Closure(string, string): void $taintLatch
     *        Monotonically elevates run taint `(string $runId, string $taintLevel)`.
     * @param Closure(string, string, string, string, array<string, mixed>, string): array<string, mixed> $confirmationGateCreator
     * @param Closure(string, string, string, string): bool $confirmationGateVerifier
     * @param Closure(string, array<string, mixed>, OperationContext): array<string, mixed> $vaulterProtocolExecutor
     *        Executes `vaulter-ai` protocol `office.search` / `office.describe` / `office.prepare`.
     * @param Closure(): int $clockSeconds
     */
    public function __construct(
        private VaulterAiWireClient $wireClient,
        private ProjectOfficeStream $streamProjector,
        private UntrustedContentSanitizer $sanitizer,
        private Closure $entitlementAndSeatChecker,
        private Closure $redisKillSwitchProbe,
        private Closure $delegationLoader,
        private Closure $controLlmCasGuard,
        private Closure $taintLatch,
        private Closure $confirmationGateCreator,
        private Closure $confirmationGateVerifier,
        private Closure $vaulterProtocolExecutor,
        private Closure $clockSeconds,
    ) {}

    #[\NoDiscard]
    public function execute(ExecuteOfficeProtocolInput|ExecuteOfficeProtocolMcpInput $input, OperationContext $ctx): ExecuteOfficeProtocolOutput
    {
        $resolvedInput = $this->normalizeInput($input);
        $verifyExplicitHostHash = $input instanceof ExecuteOfficeProtocolInput;
        $input = $resolvedInput;

        if (! in_array($input->action, self::ALLOWED_ACTIONS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.unsupported_protocol_action',
                detail: sprintf('Unsupported Office Protocol v1 action "%s".', $input->action),
                httpStatusOverride: 422,
            );
        }

        if ($input->rawArgumentsJson !== null) {
            try {
                $_ = StreamingJsonLexer::scan($input->rawArgumentsJson, zeroFloat: true);
            } catch (DuplicateJsonKeyException|JsonException $e) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'office_ai.invalid_json_arguments',
                    detail: 'Rejected duplicate or malformed JSON keys in Office protocol arguments (S02).',
                    httpStatusOverride: 400,
                    previous: $e,
                );
            }
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.company_scope_required',
                detail: 'Active company scope is required for Office Protocol v1 (S11).',
                httpStatusOverride: 403,
            );
        }

        $accountId = $ctx->accountId->value;
        $actorId = $ctx->actorUserId->value;

        // =========================================================================
        // Barrier 1: Entitlement & Personal AppSeat + Redis Kill-Switch
        // =========================================================================
        if (($this->redisKillSwitchProbe)($accountId, $input->runId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.kill_switch_active',
                detail: 'Office AI execution rejected by active Redis kill-switch.',
                httpStatusOverride: 403,
            );
        }

        if (! ($this->entitlementAndSeatChecker)($accountId, $actorId, $ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.app_seat_required',
                detail: 'Office AI requires active feature:office_ai entitlement and personal AppSeat (Barrier 1).',
                httpStatusOverride: 403,
            );
        }

        // =========================================================================
        // Barrier 3 (pre-vaulter-ai gate): Delegation TTL <= 900s, epoch & ControLLM CAS
        // =========================================================================
        $this->assertDelegationAndMetering($accountId, $companyId, $input, $ctx, $verifyExplicitHostHash);

        // =========================================================================
        // Barrier 2 & Barrier 4 by Office Protocol v1 action
        // =========================================================================
        if ($input->action === 'office.read') {
            $snapshot = $this->wireClient->getReadSnapshot(
                ctx: $ctx,
                nodeId: $input->documentId,
                cursor: is_string($input->arguments['cursor'] ?? null) ? $input->arguments['cursor'] : null,
                limit: is_int($input->arguments['limit'] ?? null) ? $input->arguments['limit'] : 10,
            );

            $cleanedExcerpt = $this->sanitizer->clean($snapshot['excerpt']);
            ($this->taintLatch)($input->runId, self::TAINT_INTERNAL_TEXT);

            $nonce = bin2hex(random_bytes(16));
            $spotlighted = sprintf(
                '<untrusted_context nonce="%s" phase="%s" taint="%s">%s</untrusted_context>',
                $nonce,
                Phase::ContextData->value,
                self::TAINT_INTERNAL_TEXT,
                htmlspecialchars($cleanedExcerpt, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            );

            return new ExecuteOfficeProtocolOutput(
                action: $input->action,
                status: 'ok',
                result: [
                    'excerpt' => $spotlighted,
                    'read_token' => $snapshot['read_token'],
                    'expires_at' => $snapshot['expires_at'],
                    'ttl_seconds' => $snapshot['ttl_seconds'],
                    'pv' => $snapshot['pv'],
                    'knk_document_id' => $snapshot['knk_document_id'],
                ],
                taintLevel: self::TAINT_INTERNAL_TEXT,
                spotlightingPhase: Phase::ContextData->value,
            );
        }

        if ($input->action === 'office.prepare') {
            $prepared = ($this->vaulterProtocolExecutor)('office.prepare', [
                'document_id' => $input->documentId,
                'arguments' => $input->arguments,
                'strict_profile' => true,
                'target_table' => 'v_document_suggestions',
            ], $ctx);

            $proposalId = (string) ($prepared['proposal_id'] ?? $input->arguments['proposal_id'] ?? '');
            $digest = (string) ($prepared['digest'] ?? hash('sha256', json_encode($input->arguments, JSON_THROW_ON_ERROR)));
            $expectedBaseRevision = (int) ($prepared['expected_base_revision'] ?? $input->arguments['expected_base_revision'] ?? 0);

            $canonicalCommitArgs = [
                'digest' => $digest,
                'document_id' => strtolower($input->documentId),
                'expected_base_revision' => $expectedBaseRevision,
                'proposal_id' => strtolower($proposalId),
            ];
            $at1Key = ConfirmationGate::computePayloadJcsHash(
                accountId: $accountId,
                companyId: $companyId,
                tool: 'office_protocol',
                args: $canonicalCommitArgs,
                entityId: strtolower($input->documentId),
                expectedVersion: $expectedBaseRevision,
            );

            $gate = ($this->confirmationGateCreator)(
                $accountId,
                $companyId,
                $actorId,
                'office_protocol',
                $canonicalCommitArgs,
                $at1Key,
            );

            return new ExecuteOfficeProtocolOutput(
                action: $input->action,
                status: 'prepared',
                result: $prepared + [
                    'idempotency_key' => $at1Key,
                    'strict_profile' => true,
                    'target_table' => 'v_document_suggestions',
                    'y_doc_mutated' => false,
                ],
                gateId: is_string($gate['gate_id'] ?? null) ? $gate['gate_id'] : null,
            );
        }

        if ($input->action === 'office.commit') {
            $proposalId = strtolower((string) ($input->arguments['proposal_id'] ?? ''));
            $digest = strtolower((string) ($input->arguments['digest'] ?? ''));
            $expectedBaseRevision = (int) ($input->arguments['expected_base_revision'] ?? -1);
            $readToken = (string) ($input->arguments['read_token'] ?? '');
            /** @var array<string, mixed> $yjsDelta */
            $yjsDelta = is_array($input->arguments['yjs_delta'] ?? null) ? $input->arguments['yjs_delta'] : [];

            $canonicalCommitArgs = [
                'digest' => $digest,
                'document_id' => strtolower($input->documentId),
                'expected_base_revision' => $expectedBaseRevision,
                'proposal_id' => $proposalId,
            ];
            $expectedAt1 = ConfirmationGate::computePayloadJcsHash(
                accountId: $accountId,
                companyId: $companyId,
                tool: 'office_protocol',
                args: $canonicalCommitArgs,
                entityId: strtolower($input->documentId),
                expectedVersion: $expectedBaseRevision,
                rawArgsJson: $input->rawArgumentsJson,
            );

            if ($input->approvalTicket === null || $input->approvalTicket === ''
                || ! hash_equals($expectedAt1, $input->approvalTicket)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'office_ai.confirmation_ticket_invalid',
                    detail: 'office.commit requires a valid ConfirmationGate RFC 8785 JCS approvalTicket (CF-19).',
                    httpStatusOverride: 403,
                );
            }

            $gateId = $input->gateId !== null ? ConfirmationGate::trimSafe($input->gateId) : '';
            if ($gateId === '' || ! ($this->confirmationGateVerifier)($accountId, $companyId, $gateId, $input->approvalTicket)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'office_ai.confirmation_gate_rejected',
                    detail: 'ConfirmationGate verification failed for office.commit.',
                    httpStatusOverride: 403,
                );
            }

            $applied = $this->wireClient->applyProposal(
                ctx: $ctx,
                nodeId: $input->documentId,
                proposalId: $proposalId,
                digest: $digest,
                expectedBaseRevision: $expectedBaseRevision,
                idempotencyKeyAt1: $expectedAt1,
                readToken: $readToken,
                yjsDelta: $yjsDelta,
            );

            $_ = $this->streamProjector->projectSinceCursor($ctx, $input->sessionId);

            return new ExecuteOfficeProtocolOutput(
                action: $input->action,
                status: 'committed_to_suggestions',
                result: $applied,
                gateId: $gateId,
            );
        }

        // office.search / office.describe
        $protocolResult = ($this->vaulterProtocolExecutor)($input->action, [
            'document_id' => $input->documentId,
            'arguments' => $input->arguments,
        ], $ctx);

        return new ExecuteOfficeProtocolOutput(
            action: $input->action,
            status: 'ok',
            result: $protocolResult,
        );
    }

    private function normalizeInput(ExecuteOfficeProtocolInput|ExecuteOfficeProtocolMcpInput $input): ExecuteOfficeProtocolInput
    {
        if ($input instanceof ExecuteOfficeProtocolInput) {
            return $input;
        }

        try {
            $_ = StreamingJsonLexer::scan($input->argumentsJson, zeroFloat: true);
            $decoded = json_decode($input->argumentsJson, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_json_arguments',
                detail: 'Rejected duplicate or malformed JSON keys in Office protocol arguments (S02).',
                httpStatusOverride: 400,
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_json_arguments',
                detail: 'Office protocol argumentsJson must decode to a JSON object.',
                httpStatusOverride: 400,
            );
        }

        /** @var array<string, mixed> $arguments */
        $arguments = $decoded;

        return new ExecuteOfficeProtocolInput(
            action: $input->action,
            runId: $input->runId,
            sessionId: $input->sessionId,
            documentId: $input->documentId,
            hostScopeHash: '',
            arguments: $arguments,
            approvalTicket: $input->approvalTicket,
            gateId: $input->gateId,
            rawArgumentsJson: $input->argumentsJson,
        );
    }

    private function assertDelegationAndMetering(
        string $accountId,
        string $companyId,
        ExecuteOfficeProtocolInput $input,
        OperationContext $ctx,
        bool $verifyExplicitHostHash = true,
    ): void {
        $delegation = ($this->delegationLoader)($companyId, $input->runId);
        if ($delegation === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.delegation_not_found',
                detail: 'Active ai.v_ai_run_delegations grant is required (Barrier 3).',
                httpStatusOverride: 403,
            );
        }

        $now = ($this->clockSeconds)();
        $ttl = $delegation['expires_at_unix'] - $delegation['created_at_unix'];
        if ($delegation['revoked_at_unix'] !== null
            || $ttl < 1
            || $ttl > self::MAX_DELEGATION_TTL_SECONDS
            || $delegation['expires_at_unix'] <= $now) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.delegation_ttl_invalid_or_expired',
                detail: sprintf('Delegation TTL must be 1..%ds and unexpired.', self::MAX_DELEGATION_TTL_SECONDS),
                httpStatusOverride: 403,
            );
        }

        if ($verifyExplicitHostHash && ! hash_equals($delegation['host_scope_hash'], $input->hostScopeHash)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.delegation_scope_mismatch',
                detail: 'Delegation host_scope_hash does not match active execution scope.',
                httpStatusOverride: 403,
            );
        }

        if ($delegation['policy_epoch_at_issue'] !== $ctx->policyEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.policy_epoch_drifted',
                detail: sprintf(
                    'Delegation policy_epoch_at_issue (%d) does not match current policyEpoch (%d).',
                    $delegation['policy_epoch_at_issue'],
                    $ctx->policyEpoch,
                ),
                httpStatusOverride: 403,
            );
        }

        if ($delegation['uses_count'] >= $delegation['max_uses']) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'office_ai.delegation_uses_exhausted',
                detail: 'Delegation max_uses limit reached.',
                httpStatusOverride: 403,
            );
        }

        ($this->controLlmCasGuard)($accountId, $companyId, $input->runId, $input->action);
    }
}
