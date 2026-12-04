<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional Outbox Sync Dispatcher for `iFina` (`S01`, `S04`, `S05`, `S06`, `ADR-N24`, `CF-22`):
 *
 * 1. Persists `core.finance.document_ready.v1` and `billing.subledger.journal_ready.v1` intents into
 *    `integration.aifina_sync_intents` BEFORE remote effects (`S05`) using deterministic
 *    `idempotency_key = SHA-256(account_id | company_id | source_entity_ref | document_revision | document_kind)`.
 * 2. Claims work via `FOR UPDATE SKIP LOCKED` with monotonic `fence_token = fence_token + 1` (`S06`) and
 *    commits the claim transaction BEFORE invoking `ProxymaSiblingGateway` (`S04`).
 * 3. On HTTP/mTLS timeout, transitions the row into `delivery_state = 'uncertain'` without blind `POST` retry;
 *    reconciles via `GET /federated/v1/operations/{operation_id}` before ever re-sending.
 * 4. Rejects stale worker writes via `WHERE id = ? AND fence_token = ?` (`S06`).
 */
final readonly class AiFinaOutboxDispatcher
{
    public const int LEASE_SECONDS = 30;
    public const int MAX_ATTEMPTS = 8;
    public const int MIN_DISPATCH_BUDGET_MS = ExposeWire::MIN_CALLER_BUDGET_MS;

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?Closure(): int $monotonicClock `(void): int` monotonic nanoseconds
     */
    public function __construct(
        private ConnectionInterface $db,
        private ProxymaSiblingGateway $gateway,
        private ?ExternalEntityLinkRepository $entityLinks = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public static function computeDeterministicIdempotencyKey(
        string $accountId,
        string $companyId,
        string $sourceEntityRef,
        int $documentRevision,
        string $documentKind,
    ): string {
        $normalizedRef = str_starts_with($sourceEntityRef, 'urn:flex:entity:')
            ? substr($sourceEntityRef, strlen('urn:flex:entity:'))
            : $sourceEntityRef;

        return hash('sha256', implode('|', [
            $accountId,
            $companyId,
            $normalizedRef,
            (string) $documentRevision,
            $documentKind,
        ]));
    }

    /**
     * Records a `FinanceDocumentReadyV1` intent inside `integration.aifina_sync_intents` (`S05`).
     * Idempotent on `(account_id, company_id, idempotency_key)`: duplicate ingest returns the existing row.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function recordFinanceDocumentReady(
        FinanceDocumentReadyV1 $document,
        ?string $accountingAccountCodeOverride = null,
    ): array {
        $sourceRef = $document->sourceEntityRef->type->value.':'.$document->sourceEntityRef->id->value;
        $idempotencyKey = self::computeDeterministicIdempotencyKey(
            accountId: $document->accountId,
            companyId: $document->companyId,
            sourceEntityRef: $sourceRef,
            documentRevision: $document->documentRevision,
            documentKind: $document->documentKind->value,
        );

        $accountCode = $accountingAccountCodeOverride
            ?? ($document->accountingDirection === 'receivable_sale' ? '62.01' : '60.01');

        $unsigned = $document->toUnsignedDocumentArray();
        $docJcsSha = hash('sha256', $this->canonicalizer->canonicalizeValue($unsigned, true));
        $signedDoc = $document->withDocumentJcsSha256($docJcsSha);
        $payloadArray = $signedDoc->toPayloadArray();
        $canonicalJson = $this->canonicalizer->canonicalizeValue($payloadArray, true);
        $payloadSha256 = hash('sha256', $canonicalJson);

        return $this->insertOrFetchIntent(
            accountId: $document->accountId,
            companyId: $document->companyId,
            operationId: $document->operationId,
            idempotencyKey: $idempotencyKey,
            sourceEventType: FinanceDocumentReadyV1::EVENT_TYPE,
            sourceEntityRef: $sourceRef,
            documentRevision: $document->documentRevision,
            accountingAccountCode: $accountCode,
            totalNetMinor: $document->totalNetMinor,
            totalVatMinor: $document->totalVatMinor,
            totalGrossMinor: $document->totalGrossMinor,
            canonicalPayloadJson: $canonicalJson,
            payloadSha256: $payloadSha256,
        );
    }

    /**
     * Records an Outbox `EventEnvelope` (`core.finance.document_ready.v1` or `billing.subledger.journal_ready.v1`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function recordEventEnvelope(EventEnvelope $envelope): array
    {
        $payload = $envelope->payload;
        $eventType = $envelope->eventType;

        if (! in_array($eventType, ['core.finance.document_ready.v1', 'billing.subledger.journal_ready.v1'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.unsupported_source_event',
                detail: sprintf('Unsupported outbox event "%s" for iFina sync intent.', $eventType),
            );
        }

        $accountId = $envelope->accountId;
        $companyId = $envelope->scopeId;
        $operationId = (string) ($payload['operation_id'] ?? $envelope->correlationId);
        $revision = max(1, (int) ($payload['document_revision'] ?? $envelope->revision));

        if ($eventType === 'billing.subledger.journal_ready.v1') {
            $invoiceId = (string) ($payload['invoice_id'] ?? $envelope->eventId);
            $sourceRef = 'billing.invoice:'.$invoiceId;
            $docKind = (string) ($payload['document_type'] ?? 'subledger_journal');
            $accountCode = '62.02';
        } else {
            $rawRef = (string) ($payload['source_entity_ref'] ?? $envelope->orderingKey);
            $sourceRef = str_starts_with($rawRef, 'urn:flex:entity:')
                ? substr($rawRef, strlen('urn:flex:entity:'))
                : $rawRef;
            $docKind = (string) ($payload['document_kind'] ?? 'commercial_invoice');
            $direction = (string) ($payload['accounting_direction'] ?? 'receivable_sale');
            $accountCode = $direction === 'payable_purchase' ? '60.01' : '62.01';
        }

        $idempotencyKey = self::computeDeterministicIdempotencyKey(
            accountId: $accountId,
            companyId: $companyId,
            sourceEntityRef: $sourceRef,
            documentRevision: $revision,
            documentKind: $docKind,
        );

        $netMinor = (int) ($payload['total_net_minor'] ?? 0);
        $vatMinor = (int) ($payload['total_vat_minor'] ?? 0);
        $grossMinor = (int) ($payload['total_gross_minor'] ?? 0);
        $canonicalJson = $this->canonicalizer->canonicalizeValue($payload, true);
        $payloadSha256 = hash('sha256', $canonicalJson);

        return $this->insertOrFetchIntent(
            accountId: $accountId,
            companyId: $companyId,
            operationId: $operationId,
            idempotencyKey: $idempotencyKey,
            sourceEventType: $eventType,
            sourceEntityRef: $sourceRef,
            documentRevision: $revision,
            accountingAccountCode: $accountCode,
            totalNetMinor: $netMinor,
            totalVatMinor: $vatMinor,
            totalGrossMinor: $grossMinor,
            canonicalPayloadJson: $canonicalJson,
            payloadSha256: $payloadSha256,
        );
    }

    /**
     * Claims a batch of dispatchable (`pending`, expired `in_flight`, or `uncertain`) intents inside a short DB transaction
     * using `FOR UPDATE SKIP LOCKED` and monotonic `fence_token = fence_token + 1` (`S06`), then performs remote I/O
     * strictly outside the DB transaction (`S04`).
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function dispatchBatch(
        string $accountId,
        int $limit,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        if ($this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: 'S04 violation: AiFinaOutboxDispatcher::dispatchBatch() must start outside any open DB transaction.',
                httpStatusOverride: 500,
            );
        }

        $anchorHrtimeNs = (int) hrtime(true);
        $readMonotonicNs = function () use ($nowMonotonicNs, $anchorHrtimeNs): int {
            if ($this->monotonicClock !== null) {
                return ($this->monotonicClock)();
            }

            return $nowMonotonicNs + max(0, ((int) hrtime(true)) - $anchorHrtimeNs);
        };

        // S03: validate remaining monotonic WireDeadlineBudget BEFORE claiming or locking any rows!
        $preClaimMonotonicNs = $readMonotonicNs();
        $this->assertSufficientRemainingBudget($deadlineMonotonicNs, $preClaimMonotonicNs, 'before claiming outbox rows');

        $claimed = $this->claimBatchWithFence($accountId, $limit);
        $results = [];

        foreach ($claimed as $idx => $intent) {
            $iterMonotonicNs = $readMonotonicNs();
            if ($this->remainingBudgetMs($deadlineMonotonicNs, $iterMonotonicNs) < self::MIN_DISPATCH_BUDGET_MS) {
                for ($remIdx = $idx, $total = count($claimed); $remIdx < $total; ++$remIdx) {
                    $remIntent = $claimed[$remIdx];
                    $remPrior = (string) ($remIntent['prior_delivery_state'] ?? 'pending');
                    $_released = $this->applyFencedOutcome(
                        intentId: (string) $remIntent['id'],
                        expectedFenceToken: (int) $remIntent['fence_token'],
                        nextDeliveryState: $remPrior === 'uncertain' ? 'uncertain' : 'pending',
                        journalEntryId: null,
                        errorCode: 'wire.deadline_exceeded',
                    );
                }
                $this->assertSufficientRemainingBudget($deadlineMonotonicNs, $iterMonotonicNs, 'during batch iteration');
            }

            $intentId = (string) $intent['id'];
            $companyId = (string) $intent['company_id'];
            $operationId = (string) $intent['operation_id'];
            $idempotencyKey = (string) $intent['idempotency_key'];
            $fenceToken = (int) $intent['fence_token'];
            $priorState = (string) $intent['prior_delivery_state'];
            /** @var array<string, mixed> $payload */
            $payload = is_array($intent['payload']) ? $intent['payload'] : [];

            // S05/S06 Barrier 2: if previously `uncertain`, reconcile by `operation_id` FIRST (never blind POST!).
            if ($priorState === 'uncertain') {
                $reconciled = $this->gateway->reconcileOperation(
                    accountId: $accountId,
                    companyId: $companyId,
                    operationId: $operationId,
                    deadlineMonotonicNs: $deadlineMonotonicNs,
                    nowMonotonicNs: $iterMonotonicNs,
                );

                if ($reconciled['state'] === 'posted_confirmed' && $reconciled['journal_entry_id'] !== null) {
                    $applied = $this->applyFencedOutcome(
                        intentId: $intentId,
                        expectedFenceToken: $fenceToken,
                        nextDeliveryState: 'posted_confirmed',
                        journalEntryId: $reconciled['journal_entry_id'],
                        errorCode: null,
                    );
                    if ($applied) {
                        $this->upsertConfirmedPostingLinks($intent, $reconciled['journal_entry_id'], $reconciled['invoice_entity_id'], $reconciled['doc_number']);
                    }
                    $results[] = [
                        'intent_id' => $intentId,
                        'operation_id' => $operationId,
                        'fence_token' => $fenceToken,
                        'delivery_state' => 'posted_confirmed',
                        'reconciled_without_repost' => true,
                        'applied' => $applied,
                    ];

                    continue;
                }

                if ($reconciled['state'] === 'still_uncertain') {
                    $applied = $this->applyFencedOutcome(
                        intentId: $intentId,
                        expectedFenceToken: $fenceToken,
                        nextDeliveryState: 'uncertain',
                        journalEntryId: null,
                        errorCode: 'aifina.reconcile_still_uncertain',
                    );
                    $results[] = [
                        'intent_id' => $intentId,
                        'operation_id' => $operationId,
                        'fence_token' => $fenceToken,
                        'delivery_state' => 'uncertain',
                        'reconciled_without_repost' => true,
                        'applied' => $applied,
                    ];

                    continue;
                }
                // Only when `state === 'absent_confirmed'` (404 from iFina) do we proceed to POST with the same operation_id!
                $iterMonotonicNs = $readMonotonicNs();
            }

            $pushResult = $this->gateway->pushSyncIntent(
                accountId: $accountId,
                companyId: $companyId,
                operationId: $operationId,
                idempotencyKey: $idempotencyKey,
                fenceToken: $fenceToken,
                payload: $payload,
                deadlineMonotonicNs: $deadlineMonotonicNs,
                nowMonotonicNs: $iterMonotonicNs,
            );

            if ($pushResult['outcome'] === 'uncertain_timeout') {
                $applied = $this->applyFencedOutcome(
                    intentId: $intentId,
                    expectedFenceToken: $fenceToken,
                    nextDeliveryState: 'uncertain',
                    journalEntryId: null,
                    errorCode: $pushResult['error_code'],
                );
                $results[] = [
                    'intent_id' => $intentId,
                    'operation_id' => $operationId,
                    'fence_token' => $fenceToken,
                    'delivery_state' => 'uncertain',
                    'reconciled_without_repost' => false,
                    'applied' => $applied,
                ];

                continue;
            }

            if ($pushResult['outcome'] === 'posted_confirmed' || $pushResult['outcome'] === 'delivered_awaiting_posting') {
                $nextState = $pushResult['outcome'];
                $applied = $this->applyFencedOutcome(
                    intentId: $intentId,
                    expectedFenceToken: $fenceToken,
                    nextDeliveryState: $nextState,
                    journalEntryId: $pushResult['journal_entry_id'],
                    errorCode: null,
                );
                if ($applied && $pushResult['journal_entry_id'] !== null) {
                    $this->upsertConfirmedPostingLinks($intent, $pushResult['journal_entry_id'], $pushResult['invoice_entity_id'], $pushResult['doc_number']);
                }
                $results[] = [
                    'intent_id' => $intentId,
                    'operation_id' => $operationId,
                    'fence_token' => $fenceToken,
                    'delivery_state' => $nextState,
                    'reconciled_without_repost' => false,
                    'applied' => $applied,
                ];

                continue;
            }

            $attemptCount = (int) ($intent['attempt_count'] ?? 1);
            $failedState = $attemptCount >= self::MAX_ATTEMPTS ? 'dead_letter' : 'pending';
            $applied = $this->applyFencedOutcome(
                intentId: $intentId,
                expectedFenceToken: $fenceToken,
                nextDeliveryState: $failedState,
                journalEntryId: null,
                errorCode: $pushResult['error_code'],
            );
            $results[] = [
                'intent_id' => $intentId,
                'operation_id' => $operationId,
                'fence_token' => $fenceToken,
                'delivery_state' => $failedState,
                'reconciled_without_repost' => false,
                'applied' => $applied,
            ];
        }

        return $results;
    }

    /**
     * S06 Fenced compare-and-set outcome update.
     * Returns `false` (`0` rows modified) when `$expectedFenceToken` is stale or row is already `posted_confirmed`.
     */
    #[\NoDiscard]
    public function applyFencedOutcome(
        string $intentId,
        int $expectedFenceToken,
        string $nextDeliveryState,
        ?string $journalEntryId,
        ?string $errorCode,
    ): bool {
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        $affected = $this->db->affectingStatement(
            <<<'SQL'
                UPDATE integration.aifina_sync_intents
                SET delivery_state = ?,
                    aifina_journal_entry_id = COALESCE(?, aifina_journal_entry_id),
                    last_error_code = ?,
                    locked_until = NULL,
                    updated_at = ?
                WHERE id = ?
                  AND fence_token = ?
                  AND delivery_state <> 'posted_confirmed'
                SQL,
            [
                $nextDeliveryState,
                $journalEntryId,
                $errorCode,
                $nowIso,
                $intentId,
                $expectedFenceToken,
            ],
        );

        return $affected > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function claimBatchWithFence(string $accountId, int $limit): array
    {
        $boundedLimit = max(1, min(100, $limit));

        return $this->db->transaction(function () use ($accountId, $boundedLimit): array {
            $now = $this->nowUtc();
            $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
            $leaseIso = $now->modify(sprintf('+%d seconds', self::LEASE_SECONDS))->format('Y-m-d\TH:i:s.u\Z');

            $rows = $this->db->select(
                <<<'SQL'
                    SELECT
                        id,
                        account_id,
                        company_id,
                        operation_id,
                        idempotency_key,
                        source_event_type,
                        source_entity_ref,
                        document_revision,
                        accounting_account_code,
                        total_net_minor,
                        total_vat_minor,
                        total_gross_minor,
                        payload_jcs,
                        payload_jcs_sha256,
                        delivery_state,
                        fence_token,
                        attempt_count,
                        cursor_seq
                    FROM integration.aifina_sync_intents
                    WHERE account_id = ?
                      AND (
                          delivery_state = 'pending'
                          OR (delivery_state IN ('in_flight', 'uncertain') AND (locked_until IS NULL OR locked_until <= ?))
                      )
                    ORDER BY cursor_seq ASC
                    LIMIT ?
                    FOR UPDATE SKIP LOCKED
                    SQL,
                [$accountId, $nowIso, $boundedLimit],
            );

            $claimed = [];
            foreach ($rows as $row) {
                $arr = (array) $row;
                $id = (string) ($arr['id'] ?? '');
                $priorState = (string) ($arr['delivery_state'] ?? 'pending');
                $nextFence = ((int) ($arr['fence_token'] ?? 0)) + 1;
                $nextAttempt = ((int) ($arr['attempt_count'] ?? 0)) + 1;

                // Keep `uncertain` visible in `prior_delivery_state` while setting `in_flight` lease in DB
                $dbClaimState = $priorState === 'uncertain' ? 'uncertain' : 'in_flight';

                $this->db->statement(
                    <<<'SQL'
                        UPDATE integration.aifina_sync_intents
                        SET delivery_state = ?,
                            fence_token = ?,
                            locked_until = ?,
                            attempt_count = ?,
                            updated_at = ?
                        WHERE id = ?
                        SQL,
                    [$dbClaimState, $nextFence, $leaseIso, $nextAttempt, $nowIso, $id],
                );

                $rawJson = $arr['payload_jcs'] ?? '{}';
                /** @var mixed $decoded */
                $decoded = is_string($rawJson)
                    ? json_decode($rawJson, true, 64, JSON_THROW_ON_ERROR)
                    : (is_array($rawJson) ? $rawJson : []);

                $arr['prior_delivery_state'] = $priorState;
                $arr['delivery_state'] = $dbClaimState;
                $arr['fence_token'] = $nextFence;
                $arr['attempt_count'] = $nextAttempt;
                $arr['payload'] = is_array($decoded) ? $decoded : [];
                $claimed[] = $arr;
            }

            return $claimed;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function insertOrFetchIntent(
        string $accountId,
        string $companyId,
        string $operationId,
        string $idempotencyKey,
        string $sourceEventType,
        string $sourceEntityRef,
        int $documentRevision,
        string $accountingAccountCode,
        int $totalNetMinor,
        int $totalVatMinor,
        int $totalGrossMinor,
        string $canonicalPayloadJson,
        string $payloadSha256,
    ): array {
        if ($totalGrossMinor !== $totalNetMinor + $totalVatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.intent_totals_mismatch',
                detail: sprintf('Sync intent gross (%d) !== net (%d) + vat (%d).', $totalGrossMinor, $totalNetMinor, $totalVatMinor),
            );
        }

        return $this->db->transaction(function () use (
            $accountId,
            $companyId,
            $operationId,
            $idempotencyKey,
            $sourceEventType,
            $sourceEntityRef,
            $documentRevision,
            $accountingAccountCode,
            $totalNetMinor,
            $totalVatMinor,
            $totalGrossMinor,
            $canonicalPayloadJson,
            $payloadSha256,
        ): array {
            $newId = UuidV7::generate();
            $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

            $this->db->statement(
                <<<'SQL'
                    INSERT INTO integration.aifina_sync_intents (
                        id,
                        account_id,
                        company_id,
                        operation_id,
                        idempotency_key,
                        source_event_type,
                        source_entity_ref,
                        document_revision,
                        accounting_account_code,
                        total_net_minor,
                        total_vat_minor,
                        total_gross_minor,
                        payload_jcs,
                        payload_jcs_sha256,
                        delivery_state,
                        fence_token,
                        attempt_count,
                        created_at,
                        updated_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, 'pending', 0, 0, ?, ?)
                    ON CONFLICT (account_id, company_id, idempotency_key) DO NOTHING
                    SQL,
                [
                    $newId,
                    $accountId,
                    $companyId,
                    $operationId,
                    $idempotencyKey,
                    $sourceEventType,
                    $sourceEntityRef,
                    $documentRevision,
                    $accountingAccountCode,
                    $totalNetMinor,
                    $totalVatMinor,
                    $totalGrossMinor,
                    $canonicalPayloadJson,
                    $payloadSha256,
                    $nowIso,
                    $nowIso,
                ],
            );

            $rows = $this->db->select(
                <<<'SQL'
                    SELECT
                        id,
                        account_id,
                        company_id,
                        operation_id,
                        idempotency_key,
                        source_event_type,
                        source_entity_ref,
                        document_revision,
                        accounting_account_code,
                        total_net_minor,
                        total_vat_minor,
                        total_gross_minor,
                        payload_jcs_sha256,
                        delivery_state,
                        fence_token,
                        aifina_journal_entry_id,
                        cursor_seq
                    FROM integration.aifina_sync_intents
                    WHERE account_id = ? AND company_id = ? AND idempotency_key = ?
                    SQL,
                [$accountId, $companyId, $idempotencyKey],
            );

            if ($rows === []) {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'aifina.intent_persist_failed',
                    detail: 'Failed to persist or locate integration.aifina_sync_intents row.',
                );
            }

            return (array) $rows[0];
        });
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function upsertConfirmedPostingLinks(
        array $intent,
        string $journalEntryId,
        ?string $invoiceEntityId,
        ?string $docNumberOverride,
    ): void {
        if ($this->entityLinks === null) {
            return;
        }

        $payload = is_array($intent['payload'] ?? null) ? $intent['payload'] : [];
        $docNumber = $docNumberOverride ?? (string) ($payload['document_number'] ?? 'POST-'.$journalEntryId);
        $docDate = (string) ($payload['document_date'] ?? $this->nowUtc()->format('Y-m-d'));
        $currency = (string) ($payload['currency'] ?? 'RUB');
        $now = $this->nowUtc();

        $_postingLink = $this->entityLinks->upsert(new ExternalEntityLink(
            id: UuidV7::generate(),
            accountId: (string) $intent['account_id'],
            companyId: (string) $intent['company_id'],
            externalEntityType: 'aifina.posting_journal',
            externalEntityId: $journalEntryId,
            externalDocNumber: $docNumber,
            externalDocDate: $docDate,
            externalStatus: 'posted',
            localEntityRef: (string) $intent['source_entity_ref'],
            linkRole: 'posting_result',
            accountingAccountCode: (string) $intent['accounting_account_code'],
            totalNetMinor: (int) $intent['total_net_minor'],
            totalVatMinor: (int) $intent['total_vat_minor'],
            totalGrossMinor: (int) $intent['total_gross_minor'],
            currency: $currency,
            lastOperationId: (string) $intent['operation_id'],
            lastSyncedAt: $now,
        ));

        if ($invoiceEntityId !== null && $invoiceEntityId !== '') {
            $_invLink = $this->entityLinks->upsert(new ExternalEntityLink(
                id: UuidV7::generate(),
                accountId: (string) $intent['account_id'],
                companyId: (string) $intent['company_id'],
                externalEntityType: 'aifina.invoice',
                externalEntityId: $invoiceEntityId,
                externalDocNumber: $docNumber,
                externalDocDate: $docDate,
                externalStatus: 'posted',
                localEntityRef: (string) $intent['source_entity_ref'],
                linkRole: 'primary_source',
                accountingAccountCode: (string) $intent['accounting_account_code'],
                totalNetMinor: (int) $intent['total_net_minor'],
                totalVatMinor: (int) $intent['total_vat_minor'],
                totalGrossMinor: (int) $intent['total_gross_minor'],
                currency: $currency,
                lastOperationId: (string) $intent['operation_id'],
                lastSyncedAt: $now,
            ));
        }
    }

    private function remainingBudgetMs(int $deadlineMonotonicNs, int $nowMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;

        return $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
    }

    private function assertSufficientRemainingBudget(int $deadlineMonotonicNs, int $nowMonotonicNs, string $stage): void
    {
        $remainingMs = $this->remainingBudgetMs($deadlineMonotonicNs, $nowMonotonicNs);
        if ($remainingMs < self::MIN_DISPATCH_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms %s (S03).',
                    $remainingMs,
                    self::MIN_DISPATCH_BUDGET_MS,
                    $stage,
                ),
                httpStatusOverride: 504,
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
