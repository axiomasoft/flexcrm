<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Contracts;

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
     * @param list<array{target_type: string, target_id: string}> $shredTargets
     * @param list<array{target_type: string, target_id: string, blocking_hold_ids: list<string>}> $blockedItems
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
     * Claims Phase 2 purge candidates under `FOR UPDATE SKIP LOCKED` enforcing all 3 S12 proofs (`B09`):
     * (1) `custody_verified_at IS NOT NULL` and non-empty `s3_version_id`;
     * (2) `pitr_oldest_recoverable_lsn > dek_shred_lsn` AND `NOW() > pitr_safe_after`;
     * (3) live `NOT EXISTS` active LegalHold re-check immediately prior to S3 DeleteObject.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function claimPitrReadyItems(DateTimeImmutable $now, string $pitrOldestRecoverableLsn, int $limit = 100): array;

    public function markItemS3Purged(string $accountId, string $itemId, DateTimeImmutable $purgedAt): void;

    /**
     * Finalizes the erasure job once all unblocked items are `s3_purged`, persisting both RKN No. 179
     * artifacts (`rkn179_log_extract` and `rkn179_act_node_id`).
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
