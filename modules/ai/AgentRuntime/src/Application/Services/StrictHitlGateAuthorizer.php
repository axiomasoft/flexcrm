<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;
use JsonException;

/**
 * Phase 2 server-side HITL authorizer & Wire committer (`CF-19`, `ADR-N31`):
 * 1) Verifies `status === 'pending'` and `TTL <= 300s` (not expired).
 * 2) Re-verifies in `Tx0`: active tariff $D_1$, personal `AppSeat` of `approverActorId` ($D_2$, zero owner bypass),
 *    required capabilities in approver's single `activeRoleId` ($D_3$, zero wildcards), and all 4 Redis epochs.
 * 3) Enforces 4-eyes SoD (`approverActorId !== requesterActorId`) for `always_two_phase` / `four_eyes_required`.
 * 4) Requires `explicitTaintWarningAcknowledged === true` when `taintEscalated === true` (`422 ai.taint_acknowledgement_required`).
 * 5) Verifies `hash_equals($gate->payloadJcsHash, $submittedPayloadJcsHash)` and acquires 24h (`86400s`) `at1:` lock.
 * 6) Executes Wire Commit (`FlexCrm-Idempotency-Key: at1:...`, `FlexCrm-Expected-Entity-Version`); releases `at1:` ONLY
 *    on `409 crm.occ_version_drift`, and appends an immutable entry to `ActionJournal` on `200 OK`.
 */
final readonly class StrictHitlGateAuthorizer
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    /** @var list<string> */
    private const array READONLY_TARIFF_STATUSES = [
        'suspended_readonly',
        'blocked_over_quota',
    ];

    /**
     * @param Closure(string, string, string, string): array{
     *   account_tariff_status: string,
     *   account_tariff_slots: list<string>,
     *   account_tariff_features: list<string>,
     *   approver_app_seats: list<string>,
     *   approver_role_capabilities: list<string>,
     *   epochs: array{pol: int, rev: int, rol: int, seat: int}
     * } $liveApproverContextResolver
     * @param Closure(string, string, array<string, mixed>, array<string, string>, int): array<string, mixed> $wireCommitInvoker
     * @param Closure(array<string, mixed>): string $actionJournalAppender
     * @param Closure(): int $clockUnix
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private ConfirmationGate $confirmationGate,
        private Closure $liveApproverContextResolver,
        private Closure $wireCommitInvoker,
        private Closure $actionJournalAppender,
        private Closure $clockUnix,
        private Closure $transactionLevelProbe,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{
     *   status: string,
     *   gate_id: string,
     *   idempotency_key: string,
     *   idempotency_ttl_seconds: int,
     *   journal_entry_id: string,
     *   outcome: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function authorizeAndCommit(
        string $accountId,
        string $companyId,
        string $gateId,
        string $approverActorId,
        string $approverActiveRoleId,
        string $submittedPayloadJcsHash,
        bool $explicitTaintWarningAcknowledged,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $rawSubmittedBody = null,
    ): array {
        // S04: Tx0 boundary assertion strictly before any Redis/Wire network I/O
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }

        // S03: monotonic WireDeadlineBudget >= 201ms
        $remainingBudgetMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        // S02: reject duplicate JSON keys / floats before processing approval body
        if ($rawSubmittedBody !== null) {
            $this->assertRawBodyLexicallyValid($rawSubmittedBody);
        }

        // Step 1: Gate lookup, status === 'pending', TTL <= 300s and not expired
        $gate = $this->loadGateOrThrow($accountId, $companyId, $gateId);
        $this->assertGatePendingAndNotExpired($accountId, $companyId, $gateId, $gate, 'approved');

        // Step 2: Live Tx0 re-verification of D1 tariff, personal AppSeat of approver (D2), D3 capability (no wildcard), and 4 Redis epochs
        $live = ($this->liveApproverContextResolver)($accountId, $companyId, $approverActorId, $approverActiveRoleId);

        $this->assertNoWildcardCapabilities($live['approver_role_capabilities']);
        $this->assertApproverLiveGrants($gate, $live, $approverActorId, $approverActiveRoleId);
        $this->assertEpochsFresh($accountId, $companyId, $gateId, $gate, $live['epochs']);

        // Step 3: 4-eyes SoD for always_two_phase / four_eyes_required
        $confirmationMode = (string) ($gate['confirmation_mode'] ?? 'required');
        $fourEyesRequired = (bool) ($gate['four_eyes_required'] ?? false) || $confirmationMode === 'always_two_phase';
        $requesterActorId = (string) ($gate['requester_actor_id'] ?? '');
        if ($fourEyesRequired && $approverActorId === $requesterActorId) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.sod_four_eyes_violation',
                detail: 'Separation of duties (4-eyes) forbids requester from approving an always_two_phase ConfirmationGate.',
                context: ['gate_id' => $gateId, 'confirmation_mode' => $confirmationMode],
                httpStatusOverride: 422,
            );
        }

        // Step 4: Taint-escalation explicit acknowledgement check
        $taintEscalated = (bool) ($gate['taint_escalated'] ?? false);
        if ($taintEscalated && ! $explicitTaintWarningAcknowledged) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.taint_acknowledgement_required',
                detail: 'Taint-escalated ConfirmationGate requires explicitTaintWarningAcknowledged === true.',
                context: ['gate_id' => $gateId],
                httpStatusOverride: 422,
            );
        }

        // Step 5: Constant-time payload JCS hash verification + 24h (`86400s`) `at1:` idempotency lock
        $storedHash = (string) ($gate['payload_jcs_hash'] ?? '');
        $toolName = (string) ($gate['tool_name'] ?? '');
        /** @var array<string, mixed> $storedArgs */
        $storedArgs = is_array($gate['args'] ?? null) ? $gate['args'] : [];
        $entityId = is_string($gate['entity_id'] ?? null) ? $gate['entity_id'] : null;
        $expectedEntityVersion = is_int($gate['expected_entity_version'] ?? null) ? $gate['expected_entity_version'] : null;

        $recomputedHash = ConfirmationGate::computePayloadJcsHash(
            accountId: $accountId,
            companyId: $companyId,
            tool: $toolName,
            args: $storedArgs,
            entityId: $entityId,
            expectedVersion: $expectedEntityVersion,
            jcs: $this->jcs,
        );

        if ($storedHash === ''
            || ! hash_equals($recomputedHash, $storedHash)
            || ! hash_equals($storedHash, $submittedPayloadJcsHash)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_hash_mismatch',
                detail: 'Submitted at1: RFC 8785 JCS payload hash does not match ConfirmationGate record.',
                context: ['gate_id' => $gateId],
                httpStatusOverride: 422,
            );
        }

        $lockAcquired = $this->confirmationGate->acquireIdempotencyLock(
            accountId: $accountId,
            companyId: $companyId,
            at1Key: $storedHash,
            gateId: $gateId,
        );

        if (! $lockAcquired) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'ai.confirmation_idempotency_conflict',
                detail: sprintf('Idempotency key "%s" is already locked for 24h; duplicate Wire Commit blocked.', $storedHash),
                context: ['gate_id' => $gateId],
                httpStatusOverride: 409,
            );
        }

        // Step 6: Wire Commit with FlexCrm-Idempotency-Key + FlexCrm-Expected-Entity-Version
        $ownerCell = (string) ($gate['owner_cell'] ?? '');
        $operationId = (string) ($gate['operation_id'] ?? '');
        $hostScopeHash = (string) ($gate['host_scope_hash'] ?? '');

        $wireHeaders = [
            'FlexCrm-Account-Id' => $accountId,
            'FlexCrm-Company-Id' => $companyId,
            'FlexCrm-Actor-Id' => $approverActorId,
            'FlexCrm-Requester-Actor-Id' => $requesterActorId,
            'FlexCrm-Active-Role-Id' => $approverActiveRoleId,
            'FlexCrm-Host-Scope-Hash' => $hostScopeHash,
            'FlexCrm-Caller-Cell' => 'ai',
            'FlexCrm-Idempotency-Key' => $storedHash,
            'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingBudgetMs,
        ];
        if ($expectedEntityVersion !== null) {
            $wireHeaders['FlexCrm-Expected-Entity-Version'] = (string) $expectedEntityVersion;
        }

        try {
            $commitOutcome = ($this->wireCommitInvoker)(
                $ownerCell,
                $operationId,
                $storedArgs,
                $wireHeaders,
                $remainingBudgetMs,
            );
        } catch (DomainProblem $problem) {
            if ($problem->errorCode === 'crm.occ_version_drift' && $problem->httpStatus() === 409) {
                $this->confirmationGate->releaseIdempotencyLock(
                    accountId: $accountId,
                    companyId: $companyId,
                    at1Key: $storedHash,
                    gateId: $gateId,
                    reason: 'crm.occ_version_drift',
                );
                $this->confirmationGate->markVersionDrift($accountId, $companyId, $gateId);

                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'crm.occ_version_drift',
                    detail: 'Target entity version drifted before Wire Commit; at1: idempotency lock released and ConfirmationGate must be recreated.',
                    context: [
                        'gate_id' => $gateId,
                        'idempotency_key_released' => true,
                        'recreate_required' => true,
                    ],
                    httpStatusOverride: 409,
                    previous: $problem,
                );
            }

            // S01/S05/S06: retain at1: lock on uncertain / non-OCC failures
            throw $problem;
        }

        // Append immutable entry to ActionJournal (ai_agt.action_journal)
        $journalEntryId = ($this->actionJournalAppender)([
            'account_id' => $accountId,
            'company_id' => $companyId,
            'gate_id' => $gateId,
            'requester_actor_id' => $requesterActorId,
            'approver_actor_id' => $approverActorId,
            'approver_role_id' => $approverActiveRoleId,
            'tool_name' => $toolName,
            'payload_jcs_hash' => $storedHash,
            'expected_entity_version' => $expectedEntityVersion,
            'decision' => 'approved',
            'taint_escalated' => $taintEscalated,
            'explicit_taint_ack' => $explicitTaintWarningAcknowledged,
            'outcome' => $commitOutcome,
            'recorded_at' => ($this->clockUnix)(),
        ]);

        $this->confirmationGate->markApproved(
            accountId: $accountId,
            companyId: $companyId,
            gateId: $gateId,
            approverActorId: $approverActorId,
            journalEntryId: $journalEntryId,
            outcome: $commitOutcome,
        );

        return [
            'status' => 'approved',
            'gate_id' => $gateId,
            'idempotency_key' => $storedHash,
            'idempotency_ttl_seconds' => ConfirmationGate::IDEMPOTENCY_LOCK_TTL_SECONDS,
            'journal_entry_id' => $journalEntryId,
            'outcome' => $commitOutcome,
        ];
    }

    /**
     * Rejects a pending 2-phase HITL ConfirmationGate and appends an immutable record to `ActionJournal`.
     *
     * @return array{status: string, gate_id: string, journal_entry_id: string, reason: string}
     */
    #[\NoDiscard]
    public function reject(
        string $accountId,
        string $companyId,
        string $gateId,
        string $approverActorId,
        string $approverActiveRoleId,
        string $reason = 'rejected_by_human',
    ): array {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }

        $gate = $this->loadGateOrThrow($accountId, $companyId, $gateId);
        $this->assertGatePendingAndNotExpired($accountId, $companyId, $gateId, $gate, 'rejected');

        $live = ($this->liveApproverContextResolver)($accountId, $companyId, $approverActorId, $approverActiveRoleId);
        $this->assertNoWildcardCapabilities($live['approver_role_capabilities']);
        $this->assertEpochsFresh($accountId, $companyId, $gateId, $gate, $live['epochs']);

        $requesterActorId = (string) ($gate['requester_actor_id'] ?? '');
        if ($approverActorId !== $requesterActorId) {
            $this->assertApproverLiveGrants($gate, $live, $approverActorId, $approverActiveRoleId);
        }

        $cleanReason = ConfirmationGate::trimSafe($reason);
        if ($cleanReason === '') {
            $cleanReason = 'rejected_by_human';
        }

        $journalEntryId = ($this->actionJournalAppender)([
            'account_id' => $accountId,
            'company_id' => $companyId,
            'gate_id' => $gateId,
            'requester_actor_id' => (string) ($gate['requester_actor_id'] ?? ''),
            'approver_actor_id' => $approverActorId,
            'approver_role_id' => $approverActiveRoleId,
            'tool_name' => (string) ($gate['tool_name'] ?? ''),
            'payload_jcs_hash' => (string) ($gate['payload_jcs_hash'] ?? ''),
            'expected_entity_version' => is_int($gate['expected_entity_version'] ?? null) ? $gate['expected_entity_version'] : null,
            'decision' => 'rejected',
            'taint_escalated' => (bool) ($gate['taint_escalated'] ?? false),
            'explicit_taint_ack' => false,
            'outcome' => ['reason' => $cleanReason],
            'recorded_at' => ($this->clockUnix)(),
        ]);

        $this->confirmationGate->markRejected(
            accountId: $accountId,
            companyId: $companyId,
            gateId: $gateId,
            approverActorId: $approverActorId,
            reason: $cleanReason,
            journalEntryId: $journalEntryId,
        );

        return [
            'status' => 'rejected',
            'gate_id' => $gateId,
            'journal_entry_id' => $journalEntryId,
            'reason' => $cleanReason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadGateOrThrow(string $accountId, string $companyId, string $gateId): array
    {
        $gate = $this->confirmationGate->loadGate($accountId, $companyId, $gateId);
        if ($gate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'ai.confirmation_gate_not_found',
                detail: sprintf('ConfirmationGate "%s" was not found in active company scope.', $gateId),
                httpStatusOverride: 404,
            );
        }

        return $gate;
    }

    /**
     * @param array<string, mixed> $gate
     */
    private function assertGatePendingAndNotExpired(
        string $accountId,
        string $companyId,
        string $gateId,
        array $gate,
        string $actionVerb,
    ): void {
        $status = (string) ($gate['status'] ?? '');
        if ($status !== 'pending') {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'ai.confirmation_gate_not_pending',
                detail: sprintf('ConfirmationGate "%s" is in status "%s" and cannot be %s.', $gateId, $status, $actionVerb),
                context: ['gate_id' => $gateId, 'status' => $status],
                httpStatusOverride: 409,
            );
        }

        $ttlSeconds = is_int($gate['ttl_seconds'] ?? null) ? $gate['ttl_seconds'] : 0;
        $createdAt = is_int($gate['created_at'] ?? null) ? $gate['created_at'] : 0;
        $ttlExpiresAt = is_int($gate['ttl_expires_at'] ?? null) ? $gate['ttl_expires_at'] : 0;
        $now = ($this->clockUnix)();

        if ($ttlSeconds < ConfirmationGate::MIN_TTL_SECONDS
            || $ttlSeconds > ConfirmationGate::MAX_TTL_SECONDS
            || ($ttlExpiresAt - $createdAt) > ConfirmationGate::MAX_TTL_SECONDS
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_ttl_exceeded',
                detail: sprintf('ConfirmationGate "%s" violates maximum TTL <= %ds invariant.', $gateId, ConfirmationGate::MAX_TTL_SECONDS),
                httpStatusOverride: 422,
            );
        }

        if ($now > $ttlExpiresAt) {
            $this->confirmationGate->markExpired($accountId, $companyId, $gateId);

            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'ai.confirmation_gate_expired',
                detail: sprintf('ConfirmationGate "%s" TTL expired at %d (now=%d).', $gateId, $ttlExpiresAt, $now),
                context: ['gate_id' => $gateId],
                httpStatusOverride: 409,
            );
        }
    }

    /**
     * @param list<string> $capabilities
     */
    private function assertNoWildcardCapabilities(array $capabilities): void
    {
        foreach ($capabilities as $cap) {
            if ($cap === '' || str_contains($cap, '*')) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.wildcard_capability_forbidden',
                    detail: sprintf('S11 Violation: wildcard capability "%s" is forbidden for approver.', $cap),
                    httpStatusOverride: 403,
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $gate
     * @param array{
     *   account_tariff_status: string,
     *   account_tariff_slots: list<string>,
     *   account_tariff_features: list<string>,
     *   approver_app_seats: list<string>,
     *   approver_role_capabilities: list<string>,
     *   epochs: array{pol: int, rev: int, rol: int, seat: int}
     * } $live
     */
    private function assertApproverLiveGrants(
        array $gate,
        array $live,
        string $approverActorId,
        string $approverActiveRoleId,
    ): void {
        if (in_array($live['account_tariff_status'], self::READONLY_TARIFF_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_readonly',
                detail: sprintf('Account tariff status "%s" blocks mutating ConfirmationGate commits.', $live['account_tariff_status']),
                httpStatusOverride: 403,
            );
        }

        $requiredSlot = (string) ($gate['required_tariff_slot'] ?? '');
        if ($requiredSlot === '' || ! in_array($requiredSlot, $live['account_tariff_slots'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: sprintf('Approver account lacks active tariff slot "%s" (D1).', $requiredSlot),
                httpStatusOverride: 403,
            );
        }

        $requiredFeature = is_string($gate['required_tariff_feature'] ?? null) ? $gate['required_tariff_feature'] : null;
        if ($requiredFeature !== null && ! in_array($requiredFeature, $live['account_tariff_features'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: sprintf('Approver account lacks active tariff feature "%s" (D1).', $requiredFeature),
                httpStatusOverride: 403,
            );
        }

        $requiredSeat = is_string($gate['required_app_seat'] ?? null) ? $gate['required_app_seat'] : null;
        if ($requiredSeat !== null && ! in_array($requiredSeat, $live['approver_app_seats'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.app_seat_required',
                detail: sprintf('Approver "%s" lacks personal AppSeat "%s" (D2, zero owner bypass).', $approverActorId, $requiredSeat),
                context: ['required_app_seat' => $requiredSeat],
                httpStatusOverride: 403,
            );
        }

        /** @var list<string> $requiredPermissions */
        $requiredPermissions = is_array($gate['required_permissions'] ?? null) ? array_values($gate['required_permissions']) : [];
        foreach ($requiredPermissions as $permission) {
            if (! in_array($permission, $live['approver_role_capabilities'], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.permission_denied',
                    detail: sprintf('Approver active role "%s" lacks required capability "%s" (D3).', $approverActiveRoleId, $permission),
                    context: ['missing_capability' => $permission],
                    httpStatusOverride: 403,
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $gate
     * @param array{pol: int, rev: int, rol: int, seat: int} $liveEpochs
     */
    private function assertEpochsFresh(
        string $accountId,
        string $companyId,
        string $gateId,
        array $gate,
        array $liveEpochs,
    ): void {
        /** @var array<string, mixed> $recordedEpochs */
        $recordedEpochs = is_array($gate['epochs_at_create'] ?? null) ? $gate['epochs_at_create'] : [];
        foreach (['pol', 'rev', 'rol', 'seat'] as $epochKey) {
            $expectedEpoch = is_int($recordedEpochs[$epochKey] ?? null) ? $recordedEpochs[$epochKey] : -1;
            $liveEpoch = $liveEpochs[$epochKey];
            if ($expectedEpoch !== $liveEpoch) {
                $this->confirmationGate->markInvalidatedEpochDrift($accountId, $companyId, $gateId);

                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'ai.confirmation_scope_epoch_drift',
                    detail: sprintf(
                        'Authz Redis epoch "%s" drifted since ConfirmationGate creation (%d -> %d); gate invalidated.',
                        $epochKey,
                        $expectedEpoch,
                        $liveEpoch,
                    ),
                    context: ['gate_id' => $gateId, 'drifted_epoch' => $epochKey],
                    httpStatusOverride: 409,
                );
            }
        }
    }

    private function assertDeadlineBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): int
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

    private function assertRawBodyLexicallyValid(string $rawBody): void
    {
        try {
            $_ = StreamingJsonLexer::scan($rawBody, zeroFloat: true);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.duplicate_json_key',
                detail: 'S02 Violation: duplicate JSON key rejected before confirmation approval.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_invalid',
                detail: 'Confirmation approval payload failed strict lexical JSON check: '.$exception->getMessage(),
                httpStatusOverride: 422,
                previous: $exception,
            );
        }
    }
}
