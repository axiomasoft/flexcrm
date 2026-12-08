<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Contracts;

use Closure;
use DateTimeImmutable;

/**
 * Domain persistence contract for 152-FZ two-phase erasure jobs, crypto-shredding,
 * S12 PITR horizon purge, and Roskomnadzor Order No. 179 act artifacts (`CF-04`).
 */
interface ErasureJobRepository
{
    /**
     * Searches `files.blob_pointers.subject_person_ids` via GIN index and linked Vault nodes.
     *
     * @return list<array{target_type: string, target_id: string, company_id?: string, node_id?: ?string}>
     */
    #[\NoDiscard]
    public function findSubjectTargets(string $accountId, string $subjectPersonId): array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findByOrchestratorRunId(string $accountId, string $orchestratorRunId): ?array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findById(string $accountId, string $erasureJobId): ?array;

    #[\NoDiscard]
    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool;

    /**
     * @param array<string, mixed> $jobData
     * @param list<array{target_type: string, target_id: string}> $items
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function createJobWithItems(array $jobData, array $items): array;

    /**
     * Phase 1 (`<= 10 ms` in 1 PG TX): crypto-shreds DEK (`dek_wrapped = NULL`), clears PII metadata,
     * records `dek_shred_lsn`, quarantines held items (`blocked_by_legal_hold`, hidden from search/AI),
     * and sets `pitr_safe_after`.
     *
     * @param list<array{target_type: string, target_id: string, company_id?: string}> $shredTargets
     * @param list<array{target_type: string, target_id: string, blocking_hold_ids: list<string>, company_id?: string}> $blockedItems
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function shredPhase1InTransaction(
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array;

    /**
     * Executes idempotency verification (`30d` JCS), subject target resolution, per-company
     * LegalHold evaluation, job/item creation, and Phase 1 DEK crypto-shredding atomically
     * inside a single PostgreSQL transaction (`<= 10 ms`, zero TOCTOU race).
     *
     * @param list<string> $explicitNodeIds
     * @param Closure(string, string): list<array{target_type: string, target_id: string, company_id?: string, node_id?: ?string}> $enumerateSubjectTargets
     * @param Closure(string, string, list<array{target_type: string, target_id: string}>): array<string, array{held: bool, hold_ids: list<string>, hold_categories: list<string>, max_retain_until: ?string}> $evaluateCompanyHolds
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function executePhase1Atomically(
        string $accountId,
        string $defaultCompanyId,
        string $actorUserId,
        string $orchestratorRunId,
        ?string $subjectPersonId,
        array $explicitNodeIds,
        string $legalBasis,
        DateTimeImmutable $statutoryDeadlineAt,
        int $pitrHorizonHours,
        string $jcsDigest,
        ?string $idempotencyKey,
        DateTimeImmutable $now,
        Closure $enumerateSubjectTargets,
        Closure $evaluateCompanyHolds,
    ): array;

    /**
     * Claims and leases Phase 2 purge candidates under `FOR UPDATE SKIP LOCKED` enforcing all 3 S12 proofs (`B09`):
     * (1) `custody_verified_at IS NOT NULL` and matching `custody_receipt_version_id = s3_version_id`;
     * (2) `pitr_oldest_recoverable_lsn > dek_shred_lsn` AND `NOW() > pitr_safe_after`;
     * (3) live `NOT EXISTS` active LegalHold re-check immediately prior to S3 DeleteObject.
     *
     * The limit counts leased job items. Each claimed item includes every matching blob pointer.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function claimPitrReadyItems(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
        ?string $accountId = null,
    ): array;

    public function markItemS3Purged(
        string $accountId,
        string $itemId,
        DateTimeImmutable $purgedAt,
        ?string $claimLeaseToken = null,
    ): void;

    public function releaseItemClaimLease(
        string $accountId,
        string $itemId,
        ?string $claimLeaseToken = null,
    ): void;

    /**
     * Persists the signed 63-FZ RKN Order No. 179 destruction act (WORM 3-year retention)
     * and returns its durable `act_node_id`.
     *
     * @param array<string, mixed> $signedActDocument
     * @param array<string, mixed> $logExtractJsonb
     */
    #[\NoDiscard]
    public function persistRkn179Act(
        string $accountId,
        array $signedActDocument,
        array $logExtractJsonb,
        ?string $erasureJobId = null,
    ): string;

    /**
     * Finalizes the erasure job once all unblocked items are `s3_purged`, persisting both RKN No. 179
     * artifacts (`rkn179_log_extract` and `rkn179_act_node_id`) and writing `files.erasure.completed.v1`
     * to the transactional outbox.
     *
     * @param array<string, mixed> $logExtractJsonb
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function completeJobWithRkn179(
        string $accountId,
        string $erasureJobId,
        array $logExtractJsonb,
        string $actNodeId,
        DateTimeImmutable $completedAt,
    ): array;

    /**
     * Transitions previously quarantined `blocked_by_legal_hold` items back to `pending_eval`
     * when the releasing hold was the last active blocker.
     */
    #[\NoDiscard]
    public function requeueBlockedItemsOnHoldReleased(string $accountId, string $holdId): int;
}
