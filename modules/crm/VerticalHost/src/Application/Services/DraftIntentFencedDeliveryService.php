<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF3WriteAdmissionGuard;
use Illuminate\Database\ConnectionInterface;
use JsonException;
use Throwable;

/**
 * C50a — Fenced delivery worker for v2 draft intents (`commerce.invoice.create_draft.v2`).
 *
 * Guarantees (`S01`, `S02`, `S04`, `S06`, `S08`, `S09`, `Z289`, `Z290`, `Z292`):
 * 1. Claims work inside a short DB transaction with monotonic `fence_token`, `lease_owner_id`,
 *    and explicit `locked_until` deadline, committing BEFORE any external I/O (`S04`).
 * 2. Before every external write call, verifies: F3 delivery enabled, active lease, company scope,
 *    assignment/mapping/policy/seat epochs, revocation status, leader mode + delegation, and
 *    canonical `h4` (`JCS(document)` SHA-256) integrity.
 * 3. Any expired `in_flight` lease escalates to `uncertain`/`unknown` (`requires_reconciliation = true`);
 *    the new owner NEVER blindly re-sends a second create-draft command.
 * 4. Late responses from a stale worker (after lease expiry or fence takeover) are rejected by
 *    `integration.aifina_apply_draft_fenced_outcome_v2` with zero local state mutations.
 * 5. Delayed responses arriving after company switch (`A -> B -> A`) or policy/grant revocation
 *    (`p7 -> p9`) are suppressed; only a fresh read under current rights surfaces the outcome.
 */
final readonly class DraftIntentFencedDeliveryService
{
    public const int DEFAULT_LEASE_SECONDS = 30;

    /** Exact `RECEIPT_SCHEMA_V2` constant from Aifina `crates/aifina-api/src/routes/sibling_deals_v2.rs`. */
    public const string RECEIPT_SCHEMA_V2 = '2.0';

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    /**
     * Claims a batch of v2 draft intents inside a short DB transaction (`FOR UPDATE SKIP LOCKED`)
     * and returns the claimed leases with monotonic `fence_token` and `locked_until`.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function claimBatchWithLease(
        string $accountId,
        string $companyId,
        string $workerId,
        int $limit = 10,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): array {
        if ($leaseSeconds < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_lease_seconds',
                detail: 'Lease duration must be at least 1 second.',
                httpStatusOverride: 422,
            );
        }

        $boundedLimit = max(1, min(100, $limit));

        return $this->db->transaction(function () use ($accountId, $companyId, $workerId, $boundedLimit, $leaseSeconds): array {
            $now = $this->nowUtc();
            $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
            $leaseIso = $now->modify(sprintf('+%d seconds', $leaseSeconds))->format('Y-m-d\TH:i:s.u\Z');

            $rows = $this->db->select(
                <<<'SQL'
                    SELECT * FROM integration.aifina_claim_draft_intents_v2(
                        ?::uuid, ?::uuid, ?, ?::timestamptz, ?::timestamptz, ?::integer
                    )
                    SQL,
                [$accountId, $companyId, $workerId, $nowIso, $leaseIso, $boundedLimit],
            );

            $claimed = [];
            foreach ($rows as $row) {
                $arr = (array) $row;
                $claimed[] = [
                    'id' => (string) ($arr['id'] ?? ''),
                    'account_id' => (string) ($arr['account_id'] ?? $accountId),
                    'company_id' => (string) ($arr['company_id'] ?? $companyId),
                    'operation_id' => (string) ($arr['operation_id'] ?? ''),
                    'basis_key_sha256' => trim((string) ($arr['basis_key_sha256'] ?? '')),
                    'attempt_key' => trim((string) ($arr['attempt_key'] ?? '')),
                    'payload_jcs' => is_string($arr['payload_jcs'] ?? null)
                        ? $arr['payload_jcs']
                        : json_encode($arr['payload_jcs'] ?? [], JSON_THROW_ON_ERROR),
                    'payload_jcs_sha256' => trim((string) ($arr['payload_jcs_sha256'] ?? '')),
                    'snapshot_revision' => (int) ($arr['snapshot_revision'] ?? 1),
                    'leader_mode' => (string) ($arr['leader_mode'] ?? ''),
                    'delegation_ref' => isset($arr['delegation_ref']) && is_string($arr['delegation_ref'])
                        ? $arr['delegation_ref']
                        : null,
                    'admission_crm_policy_epoch' => isset($arr['admission_crm_policy_epoch']) ? (int) $arr['admission_crm_policy_epoch'] : null,
                    'admission_aifina_policy_epoch' => isset($arr['admission_aifina_policy_epoch']) ? (int) $arr['admission_aifina_policy_epoch'] : null,
                    'admission_mapping_version' => isset($arr['admission_mapping_version']) ? (int) $arr['admission_mapping_version'] : null,
                    'admission_assignment_epoch' => isset($arr['admission_assignment_epoch']) ? (int) $arr['admission_assignment_epoch'] : null,
                    'admission_app_seat_epoch' => isset($arr['admission_app_seat_epoch']) ? (int) $arr['admission_app_seat_epoch'] : null,
                    'prior_delivery_state' => (string) ($arr['prior_delivery_state'] ?? 'pending'),
                    'delivery_state' => (string) ($arr['delivery_state'] ?? 'in_flight'),
                    'fence_token' => (int) ($arr['fence_token'] ?? 1),
                    'lease_owner_id' => (string) ($arr['lease_owner_id'] ?? $workerId),
                    'locked_until' => (string) ($arr['locked_until'] ?? $leaseIso),
                    'attempt_count' => (int) ($arr['attempt_count'] ?? 1),
                    'cursor_seq' => (int) ($arr['cursor_seq'] ?? 0),
                    'requires_reconciliation' => (bool) ($arr['requires_reconciliation'] ?? false),
                ];
            }

            return $claimed;
        });
    }

    /**
     * Executes fenced delivery for a single already-claimed v2 draft intent strictly OUTSIDE
     * any database transaction (`S04`).
     *
     * @param array<string, mixed> $claimed Row returned by `claimBatchWithLease()`.
     * @param Closure(array<string, mixed>): array<string, mixed> $externalSender Remote writer adapter (called ONLY when all pre-dispatch checks pass and `requires_reconciliation === false`).
     * @param ?Closure(array<string, mixed>): array<string, mixed> $reconciler Remote status reader by `k4` (C49b); called ONLY when `requires_reconciliation === true` and `reconciliationEnabled === true`.
     * @param ?Closure(): DraftDeliveryContext $postResponseContextResolver Optional fresh runtime context check after remote I/O returns (models `p7 -> p9` revocation or `A -> B -> A` company switch during in-flight I/O).
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function deliverClaimedIntent(
        array $claimed,
        DraftDeliveryContext $context,
        Closure $externalSender,
        ?Closure $reconciler = null,
        ?Closure $postResponseContextResolver = null,
        int $retryLeaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): array {
        $this->assertNoOpenTransaction('before pre-dispatch checks');

        if ($retryLeaseSeconds < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_lease_seconds',
                detail: 'Retry lease duration must be at least 1 second.',
                httpStatusOverride: 422,
            );
        }

        $intentId = (string) ($claimed['id'] ?? '');
        $operationId = (string) ($claimed['operation_id'] ?? '');
        $attemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $storedH4 = trim((string) ($claimed['payload_jcs_sha256'] ?? ''));
        $fenceToken = (int) ($claimed['fence_token'] ?? 0);
        $priorState = (string) ($claimed['prior_delivery_state'] ?? 'pending');
        $requiresReconciliation = (bool) ($claimed['requires_reconciliation'] ?? false)
            || (string) ($claimed['delivery_state'] ?? '') === 'uncertain';
        $versions = $context->versions();

        // 1. Pre-dispatch validation of lease, F3 toggle, assignment, mode, revocation, and h4.
        $preCheckFailure = $this->evaluatePreDispatchGuard($claimed, $context, $requiresReconciliation);
        if ($preCheckFailure !== null) {
            $nextDeliveryState = $requiresReconciliation ? 'uncertain' : 'pending';
            $nextLinkState = $requiresReconciliation ? 'unknown' : 'ready';
            $release = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: $nextDeliveryState,
                nextLinkState: $nextLinkState,
                preDispatchAborted: ! $requiresReconciliation,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: $preCheckFailure['problem']->errorCode,
            );

            $envelope = SiblingF3WriteAdmissionGuard::buildRefusalEnvelope(
                $preCheckFailure['problem'],
                $versions,
                $context->backRoute,
                $preCheckFailure['next_action'],
            );
            $envelope['intent_id'] = $intentId;
            $envelope['operation_id'] = $operationId;
            $envelope['attempt_key'] = $attemptKey;
            $envelope['fence_token'] = $fenceToken;
            $envelope['lease_released'] = $release['applied'];
            $envelope['rejection_reason'] = $release['rejection_reason'];
            $envelope['delivery_state'] = $release['current_delivery_state'] ?? $nextDeliveryState;
            $envelope['link_state'] = $release['current_link_state'] ?? $nextLinkState;
            $envelope['effects'] = [
                'write_requests' => 0,
                'reconcile_reads' => 0,
                'intents_created' => 0,
                'drafts_created' => 0,
                'links_reconciled' => 0,
                'dispatches_sent' => 0,
                'state_mutated' => $release['applied'] ? 1 : 0,
            ];

            return $envelope;
        }

        // 2. If outcome is uncertain (e.g. recovered from expired lease), NEVER send a second write command
        //    without reconciling C49b first and proving absence + excluded old delivery (`C50b`, `Z289`, `Z290`).
        if ($requiresReconciliation) {
            return $this->reconcileUncertainIntent(
                claimed: $claimed,
                context: $context,
                externalSender: $externalSender,
                reconciler: $reconciler,
                postResponseContextResolver: $postResponseContextResolver,
                retryLeaseSeconds: $retryLeaseSeconds,
            );
        }

        // 3. Invoke external writer strictly outside any DB transaction (`S04`).
        $this->assertNoOpenTransaction('before external draft write call');

        $dispatchPayload = [
            'intent_id' => $intentId,
            'operation_id' => $operationId,
            'basis_key_sha256' => (string) ($claimed['basis_key_sha256'] ?? ''),
            'attempt_key' => $attemptKey,
            'body_digest_sha256' => $storedH4,
            'snapshot_revision' => (int) ($claimed['snapshot_revision'] ?? 1),
            'leader_mode' => (string) ($claimed['leader_mode'] ?? ''),
            'delegation_ref' => $claimed['delegation_ref'] ?? null,
            'fence_token' => $fenceToken,
            'worker_id' => $context->workerId,
            'locked_until' => (string) ($claimed['locked_until'] ?? ''),
            'payload_jcs' => (string) ($claimed['payload_jcs'] ?? ''),
            'versions' => $versions,
        ];

        try {
            $response = $externalSender($dispatchPayload);
        } catch (Throwable $e) {
            // Lost response / network timeout: retain `uncertain`/`unknown` only if still active owner.
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.delivery_outcome_uncertain',
            );

            return [
                'allowed' => false,
                'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'error_code' => $fenced['applied'] ? 'commerce.delivery_outcome_uncertain' : 'commerce.delivery_stale_owner_rejected',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'],
                'link_state' => $fenced['current_link_state'],
                'next_action' => 'reconcile_via_current_writer',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 1,
                    'reconcile_reads' => 0,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 1,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        // 4. Re-check runtime context after remote I/O (Z292: company switch A->B->A or p7->p9 revocation).
        $postContext = $postResponseContextResolver !== null ? $postResponseContextResolver() : $context;
        $suppressionReason = $this->detectPostResponseContextDrift($context, $postContext, (string) ($claimed['leader_mode'] ?? ''));
        if ($suppressionReason !== null) {
            return [
                'allowed' => false,
                'outcome' => 'response_suppressed_context_changed',
                'stale_owner' => true,
                'response_hidden' => true,
                'rejection_reason' => $suppressionReason,
                'error_code' => 'commerce.delivery_response_suppressed',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'next_action' => 'fresh_read_in_active_scope',
                'back_route' => $postContext->backRoute,
                'versions' => $postContext->versions(),
                'effects' => [
                    'write_requests' => 1,
                    'reconcile_reads' => 0,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 1,
                    'state_mutated' => 0,
                ],
            ];
        }

        // 5. Apply remote outcome strictly under active fence_token + lease_owner_id + locked_until > now.
        return $this->commitVerifiedRemoteOutcome(
            claimed: $claimed,
            context: $postContext,
            response: $this->normalizeAttemptStatusResponse($response),
            writeRequestsCount: 1,
            reconcileReadsCount: 0,
            receiptSource: 'c49a_command',
        );
    }

    /**
     * C51 — Applies an externally obtained C49a or C49b receipt to a claimed v2 draft intent
     * after checking pre-dispatch ownership/scope/epochs/h4, without issuing any new write command.
     *
     * @param array<string, mixed> $claimed Row returned by `claimBatchWithLease()`.
     * @param array<string, mixed> $rawReceipt Raw C49a `receiptV2` or C49b `attempt_status` response.
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function applyVerifiedReceipt(
        array $claimed,
        DraftDeliveryContext $context,
        array $rawReceipt,
        string $receiptSource = 'c49b_query',
    ): array {
        $this->assertNoOpenTransaction('before applying verified receipt');

        $intentId = (string) ($claimed['id'] ?? '');
        $operationId = (string) ($claimed['operation_id'] ?? '');
        $attemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $fenceToken = (int) ($claimed['fence_token'] ?? 0);
        $versions = $context->versions();

        $preCheckFailure = $this->evaluatePreDispatchGuard($claimed, $context, true);
        if ($preCheckFailure !== null) {
            $envelope = SiblingF3WriteAdmissionGuard::buildRefusalEnvelope(
                $preCheckFailure['problem'],
                $versions,
                $context->backRoute,
                $preCheckFailure['next_action'],
            );
            $envelope['intent_id'] = $intentId;
            $envelope['operation_id'] = $operationId;
            $envelope['attempt_key'] = $attemptKey;
            $envelope['fence_token'] = $fenceToken;
            $envelope['posted_confirmed'] = false;
            $envelope['effects'] = [
                'write_requests' => 0,
                'reconcile_reads' => 0,
                'drafts_created' => 0,
                'links_reconciled' => 0,
                'dispatches_sent' => 0,
                'state_mutated' => 0,
            ];

            return $envelope;
        }

        return $this->commitVerifiedRemoteOutcome(
            claimed: $claimed,
            context: $context,
            response: $this->normalizeAttemptStatusResponse($rawReceipt),
            writeRequestsCount: 0,
            reconcileReadsCount: 0,
            receiptSource: $receiptSource,
        );
    }

    /**
     * C51 — Atomically verifies ownership, scope (`account_id`, `company_id`, `O`), `D`, `B`, `k4`, `h4`,
     * receipt schema `2.0`, draft state (`DRAFT`), and document version in one DB transaction,
     * writing `D -> d` and completing `o4` as `delivered_awaiting_posting` (NEVER `posted_confirmed`).
     *
     * @return array{
     *   applied: bool,
     *   idempotent_replay: bool,
     *   rejection_reason: ?string,
     *   current_fence_token: ?int,
     *   current_delivery_state: ?string,
     *   current_link_state: ?string,
     *   target_doc_id: ?string,
     *   cmd_receipt_id: ?string,
     *   target_doc_state: ?string,
     *   target_doc_version: ?int,
     *   legacy_write_frozen: ?bool
     * }
     */
    #[\NoDiscard]
    public function finalizeDraftReceipt(
        string $accountId,
        string $companyId,
        string $intentId,
        string $workerId,
        int $expectedFenceToken,
        string $expectedTenantOrgId,
        string $expectedDealId,
        string $expectedBasisKeySha256,
        string $expectedAttemptKey,
        string $expectedBodyDigestSha256,
        string $receiptSchemaVersion,
        string $targetDocId,
        string $cmdReceiptId,
        string $targetDocState,
        int $targetDocVersion,
        string $receiptSource = 'c49b_query',
    ): array {
        return $this->db->transaction(function () use (
            $accountId,
            $companyId,
            $intentId,
            $workerId,
            $expectedFenceToken,
            $expectedTenantOrgId,
            $expectedDealId,
            $expectedBasisKeySha256,
            $expectedAttemptKey,
            $expectedBodyDigestSha256,
            $receiptSchemaVersion,
            $targetDocId,
            $cmdReceiptId,
            $targetDocState,
            $targetDocVersion,
            $receiptSource,
        ): array {
            $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

            $rows = $this->db->select(
                <<<'SQL'
                    SELECT * FROM integration.aifina_finalize_draft_receipt_v2(
                        ?::uuid, ?::uuid, ?::uuid, ?, ?::bigint,
                        ?, ?::uuid, ?, ?, ?,
                        ?, ?, ?, ?, ?::integer, ?, ?::timestamptz
                    )
                    SQL,
                [
                    $accountId,
                    $companyId,
                    $intentId,
                    $workerId,
                    $expectedFenceToken,
                    trim($expectedTenantOrgId),
                    trim($expectedDealId),
                    trim($expectedBasisKeySha256),
                    trim($expectedAttemptKey),
                    trim($expectedBodyDigestSha256),
                    trim($receiptSchemaVersion),
                    trim($targetDocId),
                    trim($cmdReceiptId),
                    trim($targetDocState),
                    $targetDocVersion,
                    $receiptSource,
                    $nowIso,
                ],
            );

            $row = (array) ($rows[0] ?? []);

            return [
                'applied' => (bool) ($row['applied'] ?? false),
                'idempotent_replay' => (bool) ($row['idempotent_replay'] ?? false),
                'rejection_reason' => isset($row['rejection_reason']) && is_string($row['rejection_reason']) ? $row['rejection_reason'] : null,
                'current_fence_token' => isset($row['current_fence_token']) ? (int) $row['current_fence_token'] : null,
                'current_delivery_state' => isset($row['current_delivery_state']) && is_string($row['current_delivery_state']) ? $row['current_delivery_state'] : null,
                'current_link_state' => isset($row['current_link_state']) && is_string($row['current_link_state']) ? $row['current_link_state'] : null,
                'target_doc_id' => isset($row['target_doc_id']) && is_string($row['target_doc_id']) ? $row['target_doc_id'] : null,
                'cmd_receipt_id' => isset($row['cmd_receipt_id']) && is_string($row['cmd_receipt_id']) ? $row['cmd_receipt_id'] : null,
                'target_doc_state' => isset($row['target_doc_state']) && is_string($row['target_doc_state']) ? $row['target_doc_state'] : null,
                'target_doc_version' => isset($row['target_doc_version']) ? (int) $row['target_doc_version'] : null,
                'legacy_write_frozen' => isset($row['legacy_write_frozen']) ? (bool) $row['legacy_write_frozen'] : null,
            ];
        });
    }

    /**
     * Fenced DB outcome update via `integration.aifina_apply_draft_fenced_outcome_v2`.
     *
     * @return array{
     *   applied: bool,
     *   rejection_reason: ?string,
     *   current_fence_token: ?int,
     *   current_delivery_state: ?string,
     *   current_link_state: ?string,
     *   target_doc_id: ?string,
     *   cmd_receipt_id: ?string
     * }
     */
    #[\NoDiscard]
    public function applyFencedOutcome(
        string $accountId,
        string $companyId,
        string $intentId,
        string $workerId,
        int $expectedFenceToken,
        string $nextDeliveryState,
        string $nextLinkState,
        bool $preDispatchAborted,
        ?string $targetDocId,
        ?string $cmdReceiptId,
        ?string $errorCode,
    ): array {
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        $rows = $this->db->select(
            <<<'SQL'
                SELECT * FROM integration.aifina_apply_draft_fenced_outcome_v2(
                    ?::uuid, ?::uuid, ?::uuid, ?, ?::bigint, ?, ?, ?::boolean, ?, ?, ?, ?::timestamptz
                )
                SQL,
            [
                $accountId,
                $companyId,
                $intentId,
                $workerId,
                $expectedFenceToken,
                $nextDeliveryState,
                $nextLinkState,
                $preDispatchAborted ? 'true' : 'false',
                $targetDocId,
                $cmdReceiptId,
                $errorCode,
                $nowIso,
            ],
        );

        $row = (array) ($rows[0] ?? []);

        return [
            'applied' => (bool) ($row['applied'] ?? false),
            'rejection_reason' => isset($row['rejection_reason']) && is_string($row['rejection_reason']) ? $row['rejection_reason'] : null,
            'current_fence_token' => isset($row['current_fence_token']) ? (int) $row['current_fence_token'] : null,
            'current_delivery_state' => isset($row['current_delivery_state']) && is_string($row['current_delivery_state']) ? $row['current_delivery_state'] : null,
            'current_link_state' => isset($row['current_link_state']) && is_string($row['current_link_state']) ? $row['current_link_state'] : null,
            'target_doc_id' => isset($row['target_doc_id']) && is_string($row['target_doc_id']) ? $row['target_doc_id'] : null,
            'cmd_receipt_id' => isset($row['cmd_receipt_id']) && is_string($row['cmd_receipt_id']) ? $row['cmd_receipt_id'] : null,
        ];
    }

    /**
     * Atomically verifies proven absence under the current worker's active fence token and
     * claims a fresh `in_flight` lease (`fence_token + 1`) for a single retry of `o4` with the
     * exact frozen `k4` and `h4` (`C50b`, `Z290`, `S01`, `S04`, `S06`, `S08`).
     *
     * @return array{
     *   authorized: bool,
     *   rejection_reason: ?string,
     *   fence_token: ?int,
     *   operation_id: ?string,
     *   attempt_key: ?string,
     *   body_digest_sha256: ?string,
     *   delivery_state: ?string,
     *   link_state: ?string,
     *   lease_owner_id: ?string,
     *   locked_until: ?string,
     *   attempt_count: ?int,
     *   reconcile_retry_count: ?int,
     *   target_doc_id: ?string,
     *   cmd_receipt_id: ?string
     * }
     */
    #[\NoDiscard]
    public function authorizeAndClaimDraftRetry(
        string $accountId,
        string $companyId,
        string $intentId,
        string $workerId,
        int $expectedFenceToken,
        string $operationId,
        string $attemptKey,
        string $bodyDigestSha256,
        string $absenceProofRef,
        bool $oldDeliveryExcluded,
        bool $writerCurrent,
        ?int $partialEffectsCount,
        bool $retryAllowed,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): array {
        if ($leaseSeconds < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_lease_seconds',
                detail: 'Retry lease duration must be at least 1 second.',
                httpStatusOverride: 422,
            );
        }

        return $this->db->transaction(function () use (
            $accountId,
            $companyId,
            $intentId,
            $workerId,
            $expectedFenceToken,
            $operationId,
            $attemptKey,
            $bodyDigestSha256,
            $absenceProofRef,
            $oldDeliveryExcluded,
            $writerCurrent,
            $partialEffectsCount,
            $retryAllowed,
            $leaseSeconds,
        ): array {
            $now = $this->nowUtc();
            $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
            $leaseIso = $now->modify(sprintf('+%d seconds', $leaseSeconds))->format('Y-m-d\TH:i:s.u\Z');

            $rows = $this->db->select(
                <<<'SQL'
                    SELECT * FROM integration.aifina_authorize_and_claim_draft_retry_v2(
                        ?::uuid, ?::uuid, ?::uuid, ?, ?::bigint, ?::uuid, ?, ?, ?, ?::boolean, ?::boolean, ?::integer, ?::boolean, ?::timestamptz, ?::timestamptz
                    )
                    SQL,
                [
                    $accountId,
                    $companyId,
                    $intentId,
                    $workerId,
                    $expectedFenceToken,
                    $operationId,
                    $attemptKey,
                    $bodyDigestSha256,
                    trim($absenceProofRef),
                    $oldDeliveryExcluded ? 'true' : 'false',
                    $writerCurrent ? 'true' : 'false',
                    $partialEffectsCount,
                    $retryAllowed ? 'true' : 'false',
                    $nowIso,
                    $leaseIso,
                ],
            );

            $row = (array) ($rows[0] ?? []);

            return [
                'authorized' => (bool) ($row['authorized'] ?? false),
                'rejection_reason' => isset($row['rejection_reason']) && is_string($row['rejection_reason']) ? $row['rejection_reason'] : null,
                'fence_token' => isset($row['fence_token']) ? (int) $row['fence_token'] : null,
                'operation_id' => isset($row['operation_id']) && is_string($row['operation_id']) ? $row['operation_id'] : null,
                'attempt_key' => isset($row['attempt_key']) && is_string($row['attempt_key']) ? trim($row['attempt_key']) : null,
                'body_digest_sha256' => isset($row['body_digest_sha256']) && is_string($row['body_digest_sha256']) ? trim($row['body_digest_sha256']) : null,
                'delivery_state' => isset($row['delivery_state']) && is_string($row['delivery_state']) ? $row['delivery_state'] : null,
                'link_state' => isset($row['link_state']) && is_string($row['link_state']) ? $row['link_state'] : null,
                'lease_owner_id' => isset($row['lease_owner_id']) && is_string($row['lease_owner_id']) ? $row['lease_owner_id'] : null,
                'locked_until' => isset($row['locked_until']) && is_string($row['locked_until']) ? $row['locked_until'] : null,
                'attempt_count' => isset($row['attempt_count']) ? (int) $row['attempt_count'] : null,
                'reconcile_retry_count' => isset($row['reconcile_retry_count']) ? (int) $row['reconcile_retry_count'] : null,
                'target_doc_id' => isset($row['target_doc_id']) && is_string($row['target_doc_id']) ? $row['target_doc_id'] : null,
                'cmd_receipt_id' => isset($row['cmd_receipt_id']) && is_string($row['cmd_receipt_id']) ? $row['cmd_receipt_id'] : null,
            ];
        });
    }

    /**
     * @param array<string, mixed> $claimed
     * @param Closure(array<string, mixed>): array<string, mixed> $externalSender
     * @param ?Closure(array<string, mixed>): array<string, mixed> $reconciler
     * @param ?Closure(): DraftDeliveryContext $postResponseContextResolver
     * @return array<string, mixed>
     */
    private function reconcileUncertainIntent(
        array $claimed,
        DraftDeliveryContext $context,
        Closure $externalSender,
        ?Closure $reconciler,
        ?Closure $postResponseContextResolver,
        int $retryLeaseSeconds,
    ): array {
        $intentId = (string) ($claimed['id'] ?? '');
        $operationId = (string) ($claimed['operation_id'] ?? '');
        $attemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $storedBasisKey = trim((string) ($claimed['basis_key_sha256'] ?? ''));
        $storedH4 = trim((string) ($claimed['payload_jcs_sha256'] ?? ''));
        $fenceToken = (int) ($claimed['fence_token'] ?? 0);
        $versions = $context->versions();

        if (! $context->reconciliationEnabled || $reconciler === null) {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.reconciliation_unavailable',
            );

            return [
                'allowed' => false,
                'outcome' => 'uncertain_held',
                'retry_allowed' => false,
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'error_code' => 'commerce.reconciliation_unavailable',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
                'link_state' => $fenced['current_link_state'] ?? 'unknown',
                'next_action' => 'check_result_when_reader_available',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 0,
                    'reconcile_reads' => 0,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 0,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        $this->assertNoOpenTransaction('before external reconciliation read');

        try {
            $rawReadResult = $reconciler([
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'basis_key_sha256' => $storedBasisKey,
                'attempt_key' => $attemptKey,
                'expected_h4' => $storedH4,
                'body_digest_sha256' => $storedH4,
                'expected_policy_epoch' => $context->aifinaPolicyEpoch,
                'schema_version' => self::RECEIPT_SCHEMA_V2,
                'company_id' => $context->companyId,
                'worker_id' => $context->workerId,
                'fence_token' => $fenceToken,
                'versions' => $versions,
            ]);
        } catch (Throwable) {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.reconciliation_read_failed',
            );

            return [
                'allowed' => false,
                'outcome' => 'uncertain_held',
                'retry_allowed' => false,
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'error_code' => 'commerce.reconciliation_read_failed',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
                'link_state' => $fenced['current_link_state'] ?? 'unknown',
                'next_action' => 'retry_reconcile_read',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 0,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 0,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        $postContext = $postResponseContextResolver !== null ? $postResponseContextResolver() : $context;
        $suppressionReason = $this->detectPostResponseContextDrift($context, $postContext, (string) ($claimed['leader_mode'] ?? ''));
        if ($suppressionReason !== null) {
            return [
                'allowed' => false,
                'outcome' => 'response_suppressed_context_changed',
                'retry_allowed' => false,
                'stale_owner' => true,
                'response_hidden' => true,
                'rejection_reason' => $suppressionReason,
                'error_code' => 'commerce.delivery_response_suppressed',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'next_action' => 'fresh_read_in_active_scope',
                'back_route' => $postContext->backRoute,
                'versions' => $postContext->versions(),
                'effects' => [
                    'write_requests' => 0,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 0,
                    'state_mutated' => 0,
                ],
            ];
        }

        $readResult = $this->normalizeAttemptStatusResponse($rawReadResult);
        $status = (string) ($readResult['status'] ?? 'unknown');

        // C49b proven absence branch (`Z290`): retry o4 ONLY after all absence & exclusion proofs pass
        // AND all write pre-dispatch checks pass (including F3 enabled and active s6 seat).
        if ($status === 'confirmed_absent') {
            return $this->handleProvenAbsenceAndSingleRetry(
                claimed: $claimed,
                context: $postContext,
                readResult: $readResult,
                externalSender: $externalSender,
                postResponseContextResolver: $postResponseContextResolver,
                retryLeaseSeconds: $retryLeaseSeconds,
            );
        }

        // Committed/found or conflict branch: validate wire metadata and reconcile without any write command.
        if ($status === 'confirmed' || $status === 'found' || $status === 'conflict') {
            return $this->commitVerifiedRemoteOutcome(
                claimed: $claimed,
                context: $postContext,
                response: $readResult,
                writeRequestsCount: 0,
                reconcileReadsCount: 1,
                receiptSource: 'c49b_query',
            );
        }

        // All ambiguous/refusal/404/503/pending/stale-epoch outcomes hold `uncertain`/`unknown` with zero writes.
        $errorCode = match ($status) {
            'not_found_404', '404' => 'commerce.reconciliation_not_found_ambiguous',
            'forbidden_403', '403' => 'commerce.delivery_grant_revoked',
            'unavailable_503', '503' => 'commerce.reconciliation_unavailable',
            'stale_epoch', 'policy_epoch_stale' => 'commerce.delivery_policy_epoch_stale',
            'pending', 'in_progress' => 'commerce.delivery_outcome_pending',
            default => 'commerce.delivery_outcome_uncertain',
        };

        $fenced = $this->applyFencedOutcome(
            accountId: $postContext->accountId,
            companyId: $postContext->companyId,
            intentId: $intentId,
            workerId: $postContext->workerId,
            expectedFenceToken: $fenceToken,
            nextDeliveryState: 'uncertain',
            nextLinkState: 'unknown',
            preDispatchAborted: false,
            targetDocId: null,
            cmdReceiptId: null,
            errorCode: $errorCode,
        );

        $isStaleEpoch = in_array($status, ['stale_epoch', 'policy_epoch_stale'], true);

        return [
            'allowed' => false,
            'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
            'retry_allowed' => false,
            'response_hidden' => $isStaleEpoch,
            'stale_owner' => ! $fenced['applied'],
            'rejection_reason' => $fenced['rejection_reason'],
            'error_code' => $fenced['applied'] ? $errorCode : 'commerce.delivery_stale_owner_rejected',
            'intent_id' => $intentId,
            'operation_id' => $operationId,
            'attempt_key' => $attemptKey,
            'fence_token' => $fenceToken,
            'current_fence_token' => $fenced['current_fence_token'],
            'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
            'link_state' => $fenced['current_link_state'] ?? 'unknown',
            'next_action' => $isStaleEpoch ? 'reauthorize_in_active_company' : 'reconcile_via_current_writer',
            'back_route' => $postContext->backRoute,
            'versions' => $postContext->versions(),
            'effects' => [
                'write_requests' => 0,
                'reconcile_reads' => 1,
                'drafts_created' => 0,
                'links_reconciled' => 0,
                'dispatches_sent' => 0,
                'state_mutated' => $fenced['applied'] ? 1 : 0,
            ],
        ];
    }

    /**
     * Handles a C49b `confirmed_absent` response by verifying every absence/exclusion proof,
     * checking write admission preconditions (e.g. F3 enabled, s6 seat, exact epochs), atomically
     * claiming `fence_token + 1`, and dispatching EXACTLY ONE retry of `o4` with the same `k4`/`h4`.
     *
     * @param array<string, mixed> $claimed
     * @param array<string, mixed> $readResult
     * @param Closure(array<string, mixed>): array<string, mixed> $externalSender
     * @param ?Closure(): DraftDeliveryContext $postResponseContextResolver
     * @return array<string, mixed>
     */
    private function handleProvenAbsenceAndSingleRetry(
        array $claimed,
        DraftDeliveryContext $context,
        array $readResult,
        Closure $externalSender,
        ?Closure $postResponseContextResolver,
        int $retryLeaseSeconds,
    ): array {
        $intentId = (string) ($claimed['id'] ?? '');
        $operationId = (string) ($claimed['operation_id'] ?? '');
        $attemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $storedBasisKey = trim((string) ($claimed['basis_key_sha256'] ?? ''));
        $storedH4 = trim((string) ($claimed['payload_jcs_sha256'] ?? ''));
        $fenceToken = (int) ($claimed['fence_token'] ?? 0);
        $versions = $context->versions();

        $blockedReasons = $this->verifyConfirmedAbsence($readResult, $context, $attemptKey, $storedBasisKey, $storedH4);
        if ($blockedReasons !== []) {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.retry_absence_unproven',
            );

            return [
                'allowed' => false,
                'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
                'retry_allowed' => false,
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'retry_blocked_reasons' => $blockedReasons,
                'error_code' => $fenced['applied'] ? 'commerce.retry_absence_unproven' : 'commerce.delivery_stale_owner_rejected',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
                'link_state' => $fenced['current_link_state'] ?? 'unknown',
                'next_action' => 'reconcile_via_current_writer',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 0,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 0,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        // Before authorizing or sending the retry, enforce ALL write pre-dispatch checks (`Z295` F3 off,
        // `s6` seat, exact epochs, revocation, leader mode & delegation, canonical `h4`).
        $writeCheckFailure = $this->evaluatePreDispatchGuard($claimed, $context, false);
        if ($writeCheckFailure !== null) {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: $writeCheckFailure['problem']->errorCode,
            );

            $envelope = SiblingF3WriteAdmissionGuard::buildRefusalEnvelope(
                $writeCheckFailure['problem'],
                $versions,
                $context->backRoute,
                $writeCheckFailure['next_action'],
            );
            $envelope['intent_id'] = $intentId;
            $envelope['operation_id'] = $operationId;
            $envelope['attempt_key'] = $attemptKey;
            $envelope['fence_token'] = $fenceToken;
            $envelope['retry_allowed'] = false;
            $envelope['absence_proven'] = true;
            $envelope['lease_released'] = $fenced['applied'];
            $envelope['rejection_reason'] = $fenced['rejection_reason'];
            $envelope['delivery_state'] = $fenced['current_delivery_state'] ?? 'uncertain';
            $envelope['link_state'] = $fenced['current_link_state'] ?? 'unknown';
            $envelope['effects'] = [
                'write_requests' => 0,
                'reconcile_reads' => 1,
                'drafts_created' => 0,
                'links_reconciled' => 0,
                'dispatches_sent' => 0,
                'state_mutated' => $fenced['applied'] ? 1 : 0,
            ];

            return $envelope;
        }

        $absenceProofRef = trim((string) ($readResult['absence_proof_ref'] ?? ''));

        // Short DB tx (`S04`): atomically verify proof flags + fence + lease + non-rotated o4/k4/h4
        // and claim a fresh `in_flight` lease (`fence_token + 1`).
        $authorized = $this->authorizeAndClaimDraftRetry(
            accountId: $context->accountId,
            companyId: $context->companyId,
            intentId: $intentId,
            workerId: $context->workerId,
            expectedFenceToken: $fenceToken,
            operationId: $operationId,
            attemptKey: $attemptKey,
            bodyDigestSha256: $storedH4,
            absenceProofRef: $absenceProofRef,
            oldDeliveryExcluded: true,
            writerCurrent: true,
            partialEffectsCount: 0,
            retryAllowed: true,
            leaseSeconds: $retryLeaseSeconds,
        );

        if (! $authorized['authorized'] || $authorized['fence_token'] === null || $authorized['locked_until'] === null) {
            return [
                'allowed' => false,
                'outcome' => 'stale_worker_rejected',
                'retry_allowed' => false,
                'stale_owner' => true,
                'rejection_reason' => $authorized['rejection_reason'] ?? 'retry_authorization_rejected',
                'error_code' => 'commerce.retry_authorization_rejected',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $authorized['fence_token'],
                'delivery_state' => $authorized['delivery_state'],
                'link_state' => $authorized['link_state'],
                'target_doc_id' => $authorized['target_doc_id'],
                'cmd_receipt_id' => $authorized['cmd_receipt_id'],
                'next_action' => 'reconcile_via_current_writer',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 0,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 0,
                    'state_mutated' => 0,
                ],
            ];
        }

        $retryFenceToken = $authorized['fence_token'];
        $retryClaimed = $claimed;
        $retryClaimed['fence_token'] = $retryFenceToken;
        $retryClaimed['lease_owner_id'] = $authorized['lease_owner_id'] ?? $context->workerId;
        $retryClaimed['locked_until'] = $authorized['locked_until'];
        $retryClaimed['delivery_state'] = 'in_flight';
        $retryClaimed['requires_reconciliation'] = false;

        // S04: external retry MUST happen outside any DB transaction.
        $this->assertNoOpenTransaction('before single retry draft write call');

        $dispatchPayload = [
            'intent_id' => $intentId,
            'operation_id' => $operationId,
            'basis_key_sha256' => $storedBasisKey,
            'attempt_key' => $attemptKey,
            'body_digest_sha256' => $storedH4,
            'snapshot_revision' => (int) ($claimed['snapshot_revision'] ?? 1),
            'leader_mode' => (string) ($claimed['leader_mode'] ?? ''),
            'delegation_ref' => $claimed['delegation_ref'] ?? null,
            'fence_token' => $retryFenceToken,
            'worker_id' => $context->workerId,
            'locked_until' => $authorized['locked_until'],
            'payload_jcs' => (string) ($claimed['payload_jcs'] ?? ''),
            'versions' => $versions,
            'is_proven_absence_retry' => true,
            'absence_proof_ref' => $absenceProofRef,
        ];

        try {
            $retryResponse = $externalSender($dispatchPayload);
        } catch (Throwable) {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $retryFenceToken,
                nextDeliveryState: 'uncertain',
                nextLinkState: 'unknown',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.delivery_outcome_uncertain',
            );

            return [
                'allowed' => false,
                'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
                'retry_allowed' => false,
                'retried_after_proven_absence' => true,
                'absence_proof_ref' => $absenceProofRef,
                'prior_fence_token' => $fenceToken,
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'error_code' => $fenced['applied'] ? 'commerce.delivery_outcome_uncertain' : 'commerce.delivery_stale_owner_rejected',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $retryFenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'],
                'link_state' => $fenced['current_link_state'],
                'next_action' => 'reconcile_via_current_writer',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => 1,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 1,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        $postRetryContext = $postResponseContextResolver !== null ? $postResponseContextResolver() : $context;
        $suppressionReason = $this->detectPostResponseContextDrift($context, $postRetryContext, (string) ($claimed['leader_mode'] ?? ''));
        if ($suppressionReason !== null) {
            return [
                'allowed' => false,
                'outcome' => 'response_suppressed_context_changed',
                'retry_allowed' => false,
                'retried_after_proven_absence' => true,
                'absence_proof_ref' => $absenceProofRef,
                'prior_fence_token' => $fenceToken,
                'stale_owner' => true,
                'response_hidden' => true,
                'rejection_reason' => $suppressionReason,
                'error_code' => 'commerce.delivery_response_suppressed',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $retryFenceToken,
                'next_action' => 'fresh_read_in_active_scope',
                'back_route' => $postRetryContext->backRoute,
                'versions' => $postRetryContext->versions(),
                'effects' => [
                    'write_requests' => 1,
                    'reconcile_reads' => 1,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => 1,
                    'state_mutated' => 0,
                ],
            ];
        }

        $outcome = $this->commitVerifiedRemoteOutcome(
            claimed: $retryClaimed,
            context: $postRetryContext,
            response: $this->normalizeAttemptStatusResponse($retryResponse),
            writeRequestsCount: 1,
            reconcileReadsCount: 1,
            receiptSource: 'c49a_command',
        );
        $outcome['retried_after_proven_absence'] = true;
        $outcome['absence_proof_ref'] = $absenceProofRef;
        $outcome['prior_fence_token'] = $fenceToken;

        return $outcome;
    }

    /**
     * Normalizes C49a/C49b wire camelCase fields (and optional `{data, meta, headers}` envelopes)
     * into canonical snake_case keys WITHOUT overriding explicit snake_case keys (preserving `null`
     * values for strict fail-closed validation).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeAttemptStatusResponse(array $raw): array
    {
        $normalized = $raw;

        if (isset($raw['data']) && is_array($raw['data'])) {
            foreach ($raw['data'] as $k => $v) {
                if (is_string($k) && ! array_key_exists($k, $normalized)) {
                    $normalized[$k] = $v;
                }
            }
        }
        if (isset($raw['meta']) && is_array($raw['meta'])) {
            if (! array_key_exists('meta_idempotency_replayed', $normalized) && array_key_exists('idempotencyReplayed', $raw['meta'])) {
                $normalized['meta_idempotency_replayed'] = $raw['meta']['idempotencyReplayed'];
            }
            if (! array_key_exists('policy_epoch', $normalized) && array_key_exists('policyEpoch', $raw['meta'])) {
                $normalized['policy_epoch'] = $raw['meta']['policyEpoch'];
            }
            if (! array_key_exists('cmd_receipt_id', $normalized) && ! array_key_exists('cmdReceiptId', $normalized) && array_key_exists('cmdReceiptId', $raw['meta'])) {
                $normalized['cmd_receipt_id'] = $raw['meta']['cmdReceiptId'];
            }
        }
        if (isset($raw['headers']) && is_array($raw['headers'])) {
            foreach ($raw['headers'] as $hk => $hv) {
                if (is_string($hk) && strtolower($hk) === 'x-idempotency-replayed' && ! array_key_exists('header_idempotency_replayed', $normalized)) {
                    if (is_bool($hv)) {
                        $normalized['header_idempotency_replayed'] = $hv;
                    } elseif (is_string($hv)) {
                        $lower = strtolower(trim($hv));
                        if ($lower === 'true') {
                            $normalized['header_idempotency_replayed'] = true;
                        } elseif ($lower === 'false') {
                            $normalized['header_idempotency_replayed'] = false;
                        }
                    }
                }
            }
        }

        $aliases = [
            'schema_version' => 'schemaVersion',
            'org_id' => 'orgId',
            'tenant_org_id' => 'tenantOrgId',
            'deal_id' => 'dealId',
            'attempt_key' => 'attemptKey',
            'basis_key_sha256' => 'basisKeySha256',
            'body_digest_sha256' => 'bodyDigestSha256',
            'invoice_id' => 'invoiceId',
            'cmd_receipt_id' => 'cmdReceiptId',
            'document_version' => 'documentVersion',
            'digest_verified' => 'digestVerified',
            'confirmed_absent' => 'confirmedAbsent',
            'retry_allowed' => 'retryAllowed',
            'old_delivery_excluded' => 'oldDeliveryExcluded',
            'writer_current' => 'writerCurrent',
            'partial_effects_count' => 'partialEffectsCount',
            'policy_epoch' => 'policyEpoch',
            'absence_proof_ref' => 'absenceProofRef',
            'idempotency_replayed' => 'idempotencyReplayed',
            'meta_idempotency_replayed' => 'metaIdempotencyReplayed',
            'header_idempotency_replayed' => 'headerIdempotencyReplayed',
        ];
        foreach ($aliases as $snake => $camel) {
            if (! array_key_exists($snake, $normalized) && array_key_exists($camel, $normalized)) {
                $normalized[$snake] = $normalized[$camel];
            }
        }
        if (! array_key_exists('org_id', $normalized) && array_key_exists('tenant_org_id', $normalized)) {
            $normalized['org_id'] = $normalized['tenant_org_id'];
        }
        if (! array_key_exists('state', $normalized) && array_key_exists('documentState', $normalized)) {
            $normalized['state'] = $normalized['documentState'];
        }

        if (! array_key_exists('status', $normalized) && array_key_exists('outcome', $normalized)) {
            $outcome = $normalized['outcome'];
            $normalized['status'] = match ($outcome) {
                'committed' => 'found',
                'confirmed_absent' => 'confirmed_absent',
                'pending' => 'pending',
                'conflict' => 'conflict',
                default => 'unknown',
            };
        } elseif (! array_key_exists('status', $normalized) && isset($normalized['invoice_id'], $normalized['cmd_receipt_id'])) {
            $normalized['status'] = 'confirmed';
        } elseif (($normalized['status'] ?? null) === 'committed') {
            $normalized['status'] = 'found';
        }

        return $normalized;
    }

    /**
     * Strictly verifies every C49b `confirmed_absent` invariant before allowing a single retry of `o4`.
     *
     * @param array<string, mixed> $response
     * @return list<string> Empty list when all proof requirements are satisfied.
     */
    private function verifyConfirmedAbsence(
        array $response,
        DraftDeliveryContext $context,
        string $attemptKey,
        string $storedBasisKey,
        string $storedH4,
    ): array {
        $reasons = [];

        if (array_key_exists('schema_version', $response) && $response['schema_version'] !== self::RECEIPT_SCHEMA_V2) {
            $reasons[] = 'invalid_schema_version';
        }

        $returnedAttemptKey = isset($response['attempt_key']) && is_string($response['attempt_key'])
            ? trim($response['attempt_key'])
            : '';
        if ($attemptKey === '' || $returnedAttemptKey === '' || ! hash_equals($attemptKey, $returnedAttemptKey)) {
            $reasons[] = 'attempt_key_mismatch';
        }

        $returnedBasisKey = isset($response['basis_key_sha256']) && is_string($response['basis_key_sha256'])
            ? trim($response['basis_key_sha256'])
            : '';
        if ($storedBasisKey === '' || $returnedBasisKey === '' || ! hash_equals($storedBasisKey, $returnedBasisKey)) {
            $reasons[] = 'basis_key_mismatch';
        }

        if (array_key_exists('body_digest_sha256', $response) && $response['body_digest_sha256'] !== null) {
            $returnedH4 = is_string($response['body_digest_sha256']) ? trim($response['body_digest_sha256']) : '';
            if ($storedH4 === '' || $returnedH4 === '' || ! hash_equals($storedH4, $returnedH4)) {
                $reasons[] = 'body_digest_mismatch';
            }
        }

        $confirmedFlag = array_key_exists('confirmed_absent', $response)
            ? $response['confirmed_absent']
            : (($response['outcome'] ?? null) === 'confirmed_absent' ? true : false);
        if ($confirmedFlag !== true) {
            $reasons[] = 'absence_not_confirmed';
        }

        if (($response['retry_allowed'] ?? null) !== true) {
            $reasons[] = 'retry_not_allowed';
        }
        if (($response['old_delivery_excluded'] ?? null) !== true) {
            $reasons[] = 'old_delivery_not_excluded';
        }
        if (($response['writer_current'] ?? null) !== true) {
            $reasons[] = 'writer_not_current';
        }
        if (! array_key_exists('partial_effects_count', $response) || $response['partial_effects_count'] !== 0) {
            $reasons[] = 'partial_effects_not_zero';
        }
        if (array_key_exists('policy_epoch', $response) && $response['policy_epoch'] !== $context->aifinaPolicyEpoch) {
            $reasons[] = 'policy_epoch_mismatch';
        }

        $proofRef = isset($response['absence_proof_ref']) && is_string($response['absence_proof_ref'])
            ? trim($response['absence_proof_ref'])
            : '';
        if ($proofRef === '') {
            $reasons[] = 'missing_absence_proof_ref';
        }

        $invoiceId = $response['invoice_id'] ?? null;
        $cmdReceiptId = $response['cmd_receipt_id'] ?? null;
        if (
            (is_string($invoiceId) && trim($invoiceId) !== '')
            || (is_string($cmdReceiptId) && trim($cmdReceiptId) !== '')
        ) {
            $reasons[] = 'effect_present_contradicts_absence';
        }

        return $reasons;
    }

    /**
     * @param array<string, mixed> $claimed
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function commitVerifiedRemoteOutcome(
        array $claimed,
        DraftDeliveryContext $context,
        array $response,
        int $writeRequestsCount,
        int $reconcileReadsCount,
        string $receiptSource = 'c49b_query',
    ): array {
        $intentId = (string) ($claimed['id'] ?? '');
        $operationId = (string) ($claimed['operation_id'] ?? '');
        $attemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $storedBasisKey = trim((string) ($claimed['basis_key_sha256'] ?? ''));
        $storedH4 = trim((string) ($claimed['payload_jcs_sha256'] ?? ''));
        $fenceToken = (int) ($claimed['fence_token'] ?? 0);
        $versions = $context->versions();

        $status = (string) ($response['status'] ?? 'unknown');
        $returnedH4 = isset($response['body_digest_sha256']) && is_string($response['body_digest_sha256'])
            ? trim($response['body_digest_sha256'])
            : '';
        $returnedAttemptKey = isset($response['attempt_key']) && is_string($response['attempt_key'])
            ? trim($response['attempt_key'])
            : '';
        $returnedBasisKey = isset($response['basis_key_sha256']) && is_string($response['basis_key_sha256'])
            ? trim($response['basis_key_sha256'])
            : '';
        $returnedDealId = isset($response['deal_id']) && is_string($response['deal_id'])
            ? trim($response['deal_id'])
            : '';
        $hasReturnedOrgId = array_key_exists('org_id', $response) && $response['org_id'] !== null;
        $returnedOrgId = $hasReturnedOrgId && is_string($response['org_id'])
            ? trim($response['org_id'])
            : '';
        $targetDocId = isset($response['invoice_id']) && is_string($response['invoice_id']) && trim($response['invoice_id']) !== ''
            ? trim($response['invoice_id'])
            : null;
        $cmdReceiptId = isset($response['cmd_receipt_id']) && is_string($response['cmd_receipt_id']) && trim($response['cmd_receipt_id']) !== ''
            ? trim($response['cmd_receipt_id'])
            : null;
        $targetDocState = isset($response['state']) && is_string($response['state'])
            ? trim($response['state'])
            : '';
        $targetDocVersion = is_int($response['document_version'] ?? null)
            ? $response['document_version']
            : null;

        if ($status === 'confirmed' || $status === 'found') {
            $policyEpochMismatch = array_key_exists('policy_epoch', $response) && $response['policy_epoch'] !== $context->aifinaPolicyEpoch;

            if ($policyEpochMismatch) {
                $fenced = $this->applyFencedOutcome(
                    accountId: $context->accountId,
                    companyId: $context->companyId,
                    intentId: $intentId,
                    workerId: $context->workerId,
                    expectedFenceToken: $fenceToken,
                    nextDeliveryState: 'uncertain',
                    nextLinkState: 'unknown',
                    preDispatchAborted: false,
                    targetDocId: null,
                    cmdReceiptId: null,
                    errorCode: 'commerce.delivery_policy_epoch_stale',
                );

                return [
                    'allowed' => false,
                    'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
                    'retry_allowed' => false,
                    'response_hidden' => true,
                    'posted_confirmed' => false,
                    'stale_owner' => ! $fenced['applied'],
                    'rejection_reason' => $fenced['rejection_reason'],
                    'error_code' => $fenced['applied'] ? 'commerce.delivery_policy_epoch_stale' : 'commerce.delivery_stale_owner_rejected',
                    'intent_id' => $intentId,
                    'operation_id' => $operationId,
                    'attempt_key' => $attemptKey,
                    'fence_token' => $fenceToken,
                    'current_fence_token' => $fenced['current_fence_token'],
                    'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
                    'link_state' => $fenced['current_link_state'] ?? 'unknown',
                    'next_action' => 'reauthorize_in_active_company',
                    'back_route' => $context->backRoute,
                    'versions' => $versions,
                    'effects' => [
                        'write_requests' => $writeRequestsCount,
                        'reconcile_reads' => $reconcileReadsCount,
                        'drafts_created' => 0,
                        'links_reconciled' => 0,
                        'dispatches_sent' => $writeRequestsCount,
                        'state_mutated' => $fenced['applied'] ? 1 : 0,
                    ],
                ];
            }

            // C51: Check C49a replay-flag agreement (`data.idempotencyReplayed`, `meta.idempotencyReplayed`,
            // `X-Idempotency-Replayed`) and incomplete v1 responses -> hold uncertain and re-read via C49b.
            $replayFlagMismatch = $this->hasReplayFlagMismatch($response);
            $incompleteV1 = $receiptSource === 'c49a_command'
                && (! array_key_exists('schema_version', $response) || $response['schema_version'] === '1.0');
            if ($replayFlagMismatch || $incompleteV1) {
                $errCode = $replayFlagMismatch ? 'commerce.receipt_replay_flag_mismatch' : 'commerce.receipt_incomplete_v1';
                $fenced = $this->applyFencedOutcome(
                    accountId: $context->accountId,
                    companyId: $context->companyId,
                    intentId: $intentId,
                    workerId: $context->workerId,
                    expectedFenceToken: $fenceToken,
                    nextDeliveryState: 'uncertain',
                    nextLinkState: 'unknown',
                    preDispatchAborted: false,
                    targetDocId: null,
                    cmdReceiptId: null,
                    errorCode: $errCode,
                );

                return [
                    'allowed' => false,
                    'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
                    'retry_allowed' => false,
                    'posted_confirmed' => false,
                    'stale_owner' => ! $fenced['applied'],
                    'rejection_reason' => $fenced['rejection_reason'] ?? ($replayFlagMismatch ? 'replay_flag_mismatch' : 'incomplete_v1_receipt'),
                    'error_code' => $fenced['applied'] ? $errCode : 'commerce.delivery_stale_owner_rejected',
                    'intent_id' => $intentId,
                    'operation_id' => $operationId,
                    'attempt_key' => $attemptKey,
                    'fence_token' => $fenceToken,
                    'current_fence_token' => $fenced['current_fence_token'],
                    'delivery_state' => $fenced['current_delivery_state'] ?? 'uncertain',
                    'link_state' => $fenced['current_link_state'] ?? 'unknown',
                    'next_action' => 'reconcile_via_c49b',
                    'back_route' => $context->backRoute,
                    'versions' => $versions,
                    'effects' => [
                        'write_requests' => $writeRequestsCount,
                        'reconcile_reads' => $reconcileReadsCount,
                        'drafts_created' => 0,
                        'links_reconciled' => 0,
                        'dispatches_sent' => $writeRequestsCount,
                        'state_mutated' => $fenced['applied'] ? 1 : 0,
                    ],
                ];
            }

            $frozenScope = $this->extractFrozenScopeFromPayload((string) ($claimed['payload_jcs'] ?? ''));
            $frozenOrgId = $frozenScope['tenant_org_id'];
            $frozenDealId = $frozenScope['deal_id'];

            $schemaValid = ($response['schema_version'] ?? null) === self::RECEIPT_SCHEMA_V2;
            $digestVerified = ! array_key_exists('digest_verified', $response) || $response['digest_verified'] === true;
            $basisMatches = $storedBasisKey !== '' && $returnedBasisKey !== '' && hash_equals($storedBasisKey, $returnedBasisKey);
            $attemptMatches = $attemptKey !== '' && $returnedAttemptKey !== '' && hash_equals($attemptKey, $returnedAttemptKey);
            $digestMatches = $storedH4 !== '' && $returnedH4 !== '' && hash_equals($storedH4, $returnedH4);
            $dealMatches = $frozenDealId !== '' && $returnedDealId !== '' && hash_equals($frozenDealId, $returnedDealId);
            $orgRequired = $receiptSource === 'c49b_query';
            $orgMatches = $frozenOrgId !== '' && (
                ($hasReturnedOrgId && $returnedOrgId !== '' && hash_equals($frozenOrgId, $returnedOrgId))
                || (! $orgRequired && ! $hasReturnedOrgId)
            );
            $stateValid = in_array($targetDocState, ['DRAFT', 'draft'], true);
            $versionValid = $targetDocVersion !== null && $targetDocVersion >= 1;
            $docIdValid = $targetDocId !== null && preg_match('/\A[a-z]{3,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $targetDocId) === 1;
            $rcpIdValid = $cmdReceiptId !== null && preg_match('/\A(?:rcp|cmd)_[0-9A-HJKMNP-TV-Z]{26}\z/', $cmdReceiptId) === 1;

            if (
                ! $schemaValid
                || ! $digestVerified
                || ! $basisMatches
                || ! $attemptMatches
                || ! $digestMatches
                || ! $dealMatches
                || ! $orgMatches
                || ! $stateValid
                || ! $versionValid
                || ! $docIdValid
                || ! $rcpIdValid
            ) {
                $mismatchReason = match (true) {
                    ! $schemaValid => 'invalid_schema_version',
                    ! $digestVerified => 'digest_unverified',
                    ! $orgMatches => 'org_mismatch',
                    ! $dealMatches => 'deal_mismatch',
                    ! $basisMatches => 'basis_mismatch',
                    ! $attemptMatches => 'attempt_key_mismatch',
                    ! $digestMatches => 'body_digest_mismatch',
                    ! $stateValid => 'invalid_draft_state',
                    ! $versionValid => 'invalid_document_version',
                    ! $docIdValid => 'invalid_target_doc_id',
                    default => 'invalid_cmd_receipt_id',
                };

                $fenced = $this->applyFencedOutcome(
                    accountId: $context->accountId,
                    companyId: $context->companyId,
                    intentId: $intentId,
                    workerId: $context->workerId,
                    expectedFenceToken: $fenceToken,
                    nextDeliveryState: 'discrepancy_flagged',
                    nextLinkState: 'conflict',
                    preDispatchAborted: false,
                    targetDocId: null,
                    cmdReceiptId: null,
                    errorCode: 'commerce.receipt_verification_mismatch',
                );

                $isConflictOutcome = $fenced['applied'] || $fenced['rejection_reason'] === 'already_confirmed';

                return [
                    'allowed' => false,
                    'outcome' => $isConflictOutcome ? 'conflict_flagged' : 'stale_worker_rejected',
                    'posted_confirmed' => false,
                    'stale_owner' => ! $isConflictOutcome,
                    'rejection_reason' => $isConflictOutcome ? $mismatchReason : $fenced['rejection_reason'],
                    'mismatch_reason' => $mismatchReason,
                    'error_code' => $isConflictOutcome ? 'commerce.receipt_verification_mismatch' : 'commerce.delivery_stale_owner_rejected',
                    'intent_id' => $intentId,
                    'operation_id' => $operationId,
                    'attempt_key' => $attemptKey,
                    'fence_token' => $fenceToken,
                    'current_fence_token' => $fenced['current_fence_token'],
                    'delivery_state' => $fenced['current_delivery_state'],
                    'link_state' => $fenced['current_link_state'],
                    'target_doc_id' => $fenced['target_doc_id'],
                    'cmd_receipt_id' => $fenced['cmd_receipt_id'],
                    'next_action' => 'compare_receipt_with_author',
                    'back_route' => $context->backRoute,
                    'versions' => $versions,
                    'effects' => [
                        'write_requests' => $writeRequestsCount,
                        'reconcile_reads' => $reconcileReadsCount,
                        'drafts_created' => 0,
                        'links_reconciled' => 0,
                        'dispatches_sent' => $writeRequestsCount,
                        'state_mutated' => $fenced['applied'] ? 1 : 0,
                    ],
                ];
            }

            $finalized = $this->finalizeDraftReceipt(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                expectedTenantOrgId: $frozenOrgId,
                expectedDealId: $frozenDealId,
                expectedBasisKeySha256: $storedBasisKey,
                expectedAttemptKey: $attemptKey,
                expectedBodyDigestSha256: $storedH4,
                receiptSchemaVersion: self::RECEIPT_SCHEMA_V2,
                targetDocId: $targetDocId,
                cmdReceiptId: $cmdReceiptId,
                targetDocState: $targetDocState,
                targetDocVersion: $targetDocVersion,
                receiptSource: $receiptSource,
            );

            $isSuccess = $finalized['applied'] || $finalized['idempotent_replay'];
            $rejectionReason = $finalized['rejection_reason'];
            $isConflict = in_array($rejectionReason, [
                'conflicting_target_for_reconciled_basis',
                'conflicting_target_doc_id',
                'target_doc_already_bound_to_other_basis',
                'link_state_blocked',
                'basis_mismatch',
                'org_mismatch',
                'deal_mismatch',
                'attempt_key_mismatch',
                'body_digest_mismatch',
                'invalid_draft_state',
            ], true);

            return [
                'allowed' => $isSuccess,
                'outcome' => $isSuccess
                    ? 'reconciled'
                    : ($isConflict ? 'conflict_flagged' : 'stale_worker_rejected'),
                'idempotent_replay' => $finalized['idempotent_replay'],
                'posted_confirmed' => false,
                'ui_status' => $isSuccess ? 'draft_saved' : 'reconciliation_pending',
                'stale_owner' => ! $isSuccess && ! $isConflict,
                'rejection_reason' => $rejectionReason,
                'error_code' => $isSuccess
                    ? null
                    : ($isConflict ? 'commerce.receipt_verification_mismatch' : 'commerce.delivery_stale_owner_rejected'),
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'body_digest_sha256' => $storedH4,
                'fence_token' => $fenceToken,
                'current_fence_token' => $finalized['current_fence_token'],
                'delivery_state' => $finalized['current_delivery_state'],
                'link_state' => $finalized['current_link_state'],
                'target_doc_id' => $finalized['target_doc_id'],
                'cmd_receipt_id' => $finalized['cmd_receipt_id'],
                'target_doc_state' => $finalized['target_doc_state'],
                'target_doc_version' => $finalized['target_doc_version'],
                'legacy_write_frozen' => $finalized['legacy_write_frozen'],
                'next_action' => $isSuccess
                    ? 'open_draft'
                    : ($isConflict ? 'compare_receipt_with_author' : 'reconcile_via_current_writer'),
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => $writeRequestsCount,
                    'reconcile_reads' => $reconcileReadsCount,
                    'drafts_created' => $finalized['applied'] && $writeRequestsCount > 0 ? 1 : 0,
                    'links_reconciled' => $finalized['applied'] ? 1 : 0,
                    'dispatches_sent' => $writeRequestsCount,
                    'state_mutated' => $finalized['applied'] ? 1 : 0,
                ],
            ];
        }

        if ($status === 'conflict') {
            $fenced = $this->applyFencedOutcome(
                accountId: $context->accountId,
                companyId: $context->companyId,
                intentId: $intentId,
                workerId: $context->workerId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: 'discrepancy_flagged',
                nextLinkState: 'conflict',
                preDispatchAborted: false,
                targetDocId: null,
                cmdReceiptId: null,
                errorCode: 'commerce.remote_conflict',
            );

            return [
                'allowed' => false,
                'outcome' => $fenced['applied'] ? 'conflict_flagged' : 'stale_worker_rejected',
                'stale_owner' => ! $fenced['applied'],
                'rejection_reason' => $fenced['rejection_reason'],
                'error_code' => $fenced['applied'] ? 'commerce.remote_conflict' : 'commerce.delivery_stale_owner_rejected',
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'attempt_key' => $attemptKey,
                'fence_token' => $fenceToken,
                'current_fence_token' => $fenced['current_fence_token'],
                'delivery_state' => $fenced['current_delivery_state'],
                'link_state' => $fenced['current_link_state'],
                'next_action' => 'compare_revisions_and_confirm',
                'back_route' => $context->backRoute,
                'versions' => $versions,
                'effects' => [
                    'write_requests' => $writeRequestsCount,
                    'reconcile_reads' => $reconcileReadsCount,
                    'drafts_created' => 0,
                    'links_reconciled' => 0,
                    'dispatches_sent' => $writeRequestsCount,
                    'state_mutated' => $fenced['applied'] ? 1 : 0,
                ],
            ];
        }

        // `pending`, `unknown`, `not_found_404`, `timeout`, or any unrecognized status: retain `uncertain` without blind retry!
        $fenced = $this->applyFencedOutcome(
            accountId: $context->accountId,
            companyId: $context->companyId,
            intentId: $intentId,
            workerId: $context->workerId,
            expectedFenceToken: $fenceToken,
            nextDeliveryState: 'uncertain',
            nextLinkState: 'unknown',
            preDispatchAborted: false,
            targetDocId: null,
            cmdReceiptId: null,
            errorCode: 'commerce.delivery_outcome_uncertain',
        );

        return [
            'allowed' => false,
            'outcome' => $fenced['applied'] ? 'uncertain_held' : 'stale_worker_rejected',
            'stale_owner' => ! $fenced['applied'],
            'rejection_reason' => $fenced['rejection_reason'],
            'error_code' => $fenced['applied'] ? 'commerce.delivery_outcome_uncertain' : 'commerce.delivery_stale_owner_rejected',
            'intent_id' => $intentId,
            'operation_id' => $operationId,
            'attempt_key' => $attemptKey,
            'fence_token' => $fenceToken,
            'current_fence_token' => $fenced['current_fence_token'],
            'delivery_state' => $fenced['current_delivery_state'],
            'link_state' => $fenced['current_link_state'],
            'next_action' => 'reconcile_via_current_writer',
            'back_route' => $context->backRoute,
            'versions' => $versions,
            'effects' => [
                'write_requests' => $writeRequestsCount,
                'reconcile_reads' => $reconcileReadsCount,
                'drafts_created' => 0,
                'links_reconciled' => 0,
                'dispatches_sent' => $writeRequestsCount,
                'state_mutated' => $fenced['applied'] ? 1 : 0,
            ],
        ];
    }

    /**
     * Evaluates all C50a pre-dispatch invariants before any external call.
     *
     * @param array<string, mixed> $claimed
     * @return ?array{problem: DomainProblem, next_action: string}
     */
    private function evaluatePreDispatchGuard(
        array $claimed,
        DraftDeliveryContext $context,
        bool $requiresReconciliation,
    ): ?array {
        // 1. Active lease still valid right now (fail closed on missing/malformed timestamp).
        $lockedUntilRaw = trim((string) ($claimed['locked_until'] ?? ''));
        $lockedUntil = null;
        if ($lockedUntilRaw !== '') {
            try {
                $lockedUntil = new DateTimeImmutable($lockedUntilRaw);
            } catch (Throwable) {
                $lockedUntil = null;
            }
        }
        if ($lockedUntil === null || $this->nowUtc() >= $lockedUntil) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.delivery_lease_expired',
                    detail: 'Worker delivery lease expired before external call; zero requests sent.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'reconcile_via_current_writer',
            ];
        }

        $leaseOwner = trim((string) ($claimed['lease_owner_id'] ?? ''));
        $workerId = trim($context->workerId);
        if ($leaseOwner === '' || $workerId === '' || $leaseOwner !== $workerId) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.delivery_owner_mismatch',
                    detail: 'Claimed lease belongs to another worker; zero requests sent.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'reconcile_via_current_writer',
            ];
        }

        // 2. Scope match (company switch A -> B blocks dispatch for A).
        if ((string) ($claimed['account_id'] ?? '') !== $context->accountId || (string) ($claimed['company_id'] ?? '') !== $context->companyId) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'commerce.delivery_company_mismatch',
                    detail: 'Active company scope does not match claimed intent company.',
                    httpStatusOverride: 403,
                ),
                'next_action' => 'return_to_origin_company',
            ];
        }

        // 3. F3 disabled stops all new outbound write dispatches (`Z295` / `C50a`).
        //    Note: reconciliation reads for already-sent uncertain intents may still run when explicitly enabled.
        if (! $requiresReconciliation && ! $context->f3DeliveryEnabled) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'commerce.f3_delivery_disabled',
                    detail: 'F3 draft delivery is disabled; pending intent remains paused with zero outbound writes.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'enable_f3_or_reconcile',
            ];
        }

        // 4. Revocation check (`Z292`: grant / session / delegation revoked).
        if ($context->grantRevoked || $context->sessionRevoked) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'commerce.delivery_grant_revoked',
                    detail: 'Write grant or session has been revoked; outbound call blocked while o4 remains for reconciliation.',
                    httpStatusOverride: 403,
                ),
                'next_action' => 'reauthorize_in_active_company',
            ];
        }

        // 5. Assignment, mapping (`m3`), policy (`p7`), and seat (`s6`) freshness checks (strict fail-closed).
        $admittedAssignment = $this->parsePositiveEpoch($claimed['admission_assignment_epoch'] ?? null);
        if ($admittedAssignment === null || $context->assignmentEpoch < 1 || $admittedAssignment !== $context->assignmentEpoch) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.delivery_assignment_changed',
                    detail: 'Company/tenant assignment epoch is missing, invalid, or changed since intent reservation.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'reconcile_after_assignment_check',
            ];
        }

        $admittedMapping = $this->parsePositiveEpoch($claimed['admission_mapping_version'] ?? null);
        if ($admittedMapping === null || $context->mappingVersion < 1 || $admittedMapping !== $context->mappingVersion) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.delivery_mapping_changed',
                    detail: 'Mapping version m3 is missing, invalid, or changed since intent reservation.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'reconcile_after_mapping_check',
            ];
        }

        $admittedCrmPolicy = $this->parsePositiveEpoch($claimed['admission_crm_policy_epoch'] ?? null);
        $admittedAifinaPolicy = $this->parsePositiveEpoch($claimed['admission_aifina_policy_epoch'] ?? null);
        $policyInvalid = $admittedCrmPolicy === null
            || $admittedAifinaPolicy === null
            || $context->crmPolicyEpoch < 1
            || $context->aifinaPolicyEpoch < 1
            || $context->roleEpoch < 1
            || $context->appGrantEpoch < 1;
        $policyMismatch = $policyInvalid || (
            $requiresReconciliation
                ? ($context->crmPolicyEpoch < $admittedCrmPolicy || $context->aifinaPolicyEpoch < $admittedAifinaPolicy)
                : ($admittedCrmPolicy !== $context->crmPolicyEpoch || $admittedAifinaPolicy !== $context->aifinaPolicyEpoch)
        );
        if ($policyMismatch) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'commerce.delivery_policy_epoch_stale',
                    detail: 'Policy, role, or grant epoch is missing, invalid, or changed since intent reservation; re-admission required.',
                    httpStatusOverride: 403,
                ),
                'next_action' => 'reauthorize_in_active_company',
            ];
        }

        $admittedSeatEpoch = $this->parsePositiveEpoch($claimed['admission_app_seat_epoch'] ?? null);
        if (
            $admittedSeatEpoch === null
            || $context->appSeatEpoch < 1
            || (
                ! $requiresReconciliation
                && (
                    ! $context->aifinaLeaseConfirmed
                    || $context->seatReadOnlyOverQuota
                    || $admittedSeatEpoch !== $context->appSeatEpoch
                )
            )
        ) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'commerce.delivery_seat_unavailable',
                    detail: 'Aifina seat lease s6 is missing, invalid, unconfirmed, over-quota, or stale; waiting does not free a seat.',
                    httpStatusOverride: 403,
                ),
                'next_action' => 'wait_confirmed_seat_release',
            ];
        }

        // 6. Leader mode & delegation check (`режим`).
        $intentLeaderMode = (string) ($claimed['leader_mode'] ?? '');
        if (
            ! in_array($context->configuredLeaderMode, ['command', 'event'], true)
            || $intentLeaderMode !== $context->configuredLeaderMode
        ) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'commerce.delivery_mode_mismatch',
                    detail: sprintf(
                        'Claimed intent leader_mode "%s" does not match configured mode "%s".',
                        $intentLeaderMode,
                        $context->configuredLeaderMode,
                    ),
                    httpStatusOverride: 409,
                ),
                'next_action' => 'reconcile_existing_attempt',
            ];
        }

        if ($intentLeaderMode === 'event') {
            $delegationRef = is_string($claimed['delegation_ref'] ?? null) ? trim($claimed['delegation_ref']) : '';
            if (! $context->backgroundDelegationApproved || $context->delegationRevoked || $delegationRef === '') {
                return [
                    'problem' => new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'commerce.delivery_delegation_invalid',
                        detail: 'Background event delivery requires active approved delegation.',
                        httpStatusOverride: 403,
                    ),
                    'next_action' => 'reauthorize_delegation',
                ];
            }
        }

        // 7. Strict `h4` integrity check over canonicalized `payload_jcs` (`S02`).
        $rawPayload = (string) ($claimed['payload_jcs'] ?? '');
        $storedH4 = trim((string) ($claimed['payload_jcs_sha256'] ?? ''));
        $storedAttemptKey = trim((string) ($claimed['attempt_key'] ?? ''));
        $storedOperationId = trim((string) ($claimed['operation_id'] ?? ''));
        $storedBasisKey = trim((string) ($claimed['basis_key_sha256'] ?? ''));

        try {
            $canonicalPayload = $this->canonicalizer->canonicalize($rawPayload, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonicalPayload, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.delivery_payload_corrupted',
                    detail: 'Stored payload_jcs failed strict RFC 8785 validation.',
                    httpStatusOverride: 422,
                ),
                'next_action' => 'inspect_intent_integrity',
            ];
        }

        if (! is_array($decoded) || ! is_array($decoded['document'] ?? null) || ! is_array($decoded['attempt'] ?? null)) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.delivery_payload_corrupted',
                    detail: 'Stored payload_jcs is missing required attempt or document section.',
                    httpStatusOverride: 422,
                ),
                'next_action' => 'inspect_intent_integrity',
            ];
        }

        $computedH4 = hash('sha256', $this->canonicalizer->canonicalizeValue($decoded['document'], true));
        $payloadH4 = is_string($decoded['attempt']['bodyDigestSha256'] ?? null) ? trim($decoded['attempt']['bodyDigestSha256']) : '';
        $payloadAttemptKey = is_string($decoded['attempt']['attemptKey'] ?? null) ? trim($decoded['attempt']['attemptKey']) : '';
        $payloadOpId = is_string($decoded['attempt']['operationId'] ?? null) ? trim($decoded['attempt']['operationId']) : '';
        $payloadBasisKey = is_string($decoded['basisKeySha256'] ?? null) ? trim($decoded['basisKeySha256']) : '';

        if (
            $storedH4 === ''
            || $payloadH4 === ''
            || $storedAttemptKey === ''
            || $payloadAttemptKey === ''
            || $storedOperationId === ''
            || $payloadOpId === ''
            || $storedBasisKey === ''
            || $payloadBasisKey === ''
            || ! hash_equals($storedH4, $computedH4)
            || ! hash_equals($storedH4, $payloadH4)
            || ! hash_equals($storedAttemptKey, $payloadAttemptKey)
            || ! hash_equals($storedOperationId, $payloadOpId)
            || ! hash_equals($storedBasisKey, $payloadBasisKey)
        ) {
            return [
                'problem' => new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.delivery_h4_mismatch',
                    detail: 'Pre-dispatch h4/k4/o4 integrity check failed; outbound write blocked.',
                    httpStatusOverride: 409,
                ),
                'next_action' => 'inspect_intent_integrity',
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function hasReplayFlagMismatch(array $response): bool
    {
        $flags = [];
        foreach (['idempotency_replayed', 'meta_idempotency_replayed', 'header_idempotency_replayed'] as $key) {
            if (array_key_exists($key, $response) && $response[$key] !== null) {
                if (! is_bool($response[$key])) {
                    return true;
                }
                $flags[] = $response[$key];
            }
        }
        if (count($flags) < 2) {
            return false;
        }
        $first = $flags[0];
        foreach ($flags as $flag) {
            if ($flag !== $first) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts frozen `tenantOrgId` (`O`) and `dealId` (`D`) from the immutable `payload_jcs` of `o4`.
     *
     * @return array{tenant_org_id: string, deal_id: string}
     */
    private function extractFrozenScopeFromPayload(string $rawPayload): array
    {
        try {
            $canonical = $this->canonicalizer->canonicalize($rawPayload, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            return ['tenant_org_id' => '', 'deal_id' => ''];
        }

        if (! is_array($decoded)) {
            return ['tenant_org_id' => '', 'deal_id' => ''];
        }

        $orgId = is_array($decoded['basis'] ?? null) && is_string($decoded['basis']['tenantOrgId'] ?? null)
            ? trim($decoded['basis']['tenantOrgId'])
            : '';
        $dealId = is_array($decoded['document'] ?? null) && is_string($decoded['document']['dealId'] ?? null)
            ? trim($decoded['document']['dealId'])
            : '';

        return [
            'tenant_org_id' => $orgId,
            'deal_id' => $dealId,
        ];
    }

    private function parsePositiveEpoch(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]*\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function detectPostResponseContextDrift(
        DraftDeliveryContext $before,
        DraftDeliveryContext $after,
        string $intentLeaderMode,
    ): ?string {
        if ($after->accountId !== $before->accountId || $after->companyId !== $before->companyId) {
            return 'company_context_switched';
        }
        if ($after->grantRevoked || $after->sessionRevoked) {
            return 'grant_or_session_revoked';
        }
        if ($intentLeaderMode === 'event' && ($after->delegationRevoked || ! $after->backgroundDelegationApproved)) {
            return 'delegation_revoked_or_unapproved';
        }
        if ($after->configuredLeaderMode !== $intentLeaderMode) {
            return 'leader_mode_changed';
        }
        if (
            $after->crmPolicyEpoch < 1
            || $after->aifinaPolicyEpoch < 1
            || $after->appGrantEpoch < 1
            || $after->roleEpoch < 1
            || $after->assignmentEpoch < 1
            || $after->mappingVersion < 1
            || $after->appSeatEpoch < 1
        ) {
            return 'policy_or_grant_epoch_invalid';
        }
        if (
            $after->crmPolicyEpoch !== $before->crmPolicyEpoch
            || $after->aifinaPolicyEpoch !== $before->aifinaPolicyEpoch
            || $after->appGrantEpoch !== $before->appGrantEpoch
            || $after->roleEpoch !== $before->roleEpoch
        ) {
            return 'policy_or_grant_epoch_changed';
        }
        if ($after->assignmentEpoch !== $before->assignmentEpoch || $after->mappingVersion !== $before->mappingVersion) {
            return 'assignment_or_mapping_changed';
        }

        return null;
    }

    private function assertNoOpenTransaction(string $stage): void
    {
        if ($this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: sprintf('S04 violation: DraftIntentFencedDeliveryService must not hold an open DB transaction %s.', $stage),
                httpStatusOverride: 500,
            );
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
