<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * PostgreSQL 19 repository for 152-FZ two-phase erasure jobs, GIN subject enumeration,
 * Phase 1 DEK crypto-shredding (`pg_current_wal_lsn()`), and Phase 2 S12 PITR purge claims.
 */
final readonly class PgErasureJobRepository implements ErasureJobRepository
{
    public function __construct(private DatabaseManager $database) {}

    public function findSubjectTargets(string $accountId, string $subjectPersonId): array
    {
        $rows = $this->database->connection('pgsql')->select(
            <<<'SQL'
            SELECT
                bp.id::text AS target_id,
                bp.company_id::text AS company_id,
                bp.owner_entity_id::text AS owner_entity_id,
                bp.owner_entity_type
            FROM files.blob_pointers bp
            WHERE bp.account_id = ?::uuid
              AND bp.subject_person_ids @> ARRAY[?::uuid]
              AND bp.dek_shred_lsn IS NULL
            ORDER BY bp.created_at ASC, bp.id ASC
            SQL,
            [$accountId, $subjectPersonId],
            false,
        );

        $targets = [];
        foreach ($rows as $row) {
            $targets[] = [
                'target_type' => 'blob_pointer',
                'target_id' => (string) $row->target_id,
                'company_id' => (string) $row->company_id,
                'node_id' => $row->owner_entity_type === 'files.node' ? (string) $row->owner_entity_id : null,
            ];
        }

        return $targets;
    }

    public function findByOrchestratorRunId(string $accountId, string $orchestratorRunId): ?array
    {
        $job = $this->database->connection('pgsql')->selectOne(
            <<<'SQL'
            SELECT id, account_id, orchestrator_run_id, subject_person_id, legal_basis,
                   statutory_deadline_at, state, pitr_safe_after, rkn179_log_extract,
                   rkn179_act_node_id, created_at, completed_at
            FROM files.erasure_jobs
            WHERE account_id = ?::uuid AND orchestrator_run_id = ?::uuid
            SQL,
            [$accountId, $orchestratorRunId],
            false,
        );

        return $job !== null ? $this->hydrateJob($accountId, (array) $job) : null;
    }

    public function findById(string $accountId, string $erasureJobId): ?array
    {
        $job = $this->database->connection('pgsql')->selectOne(
            <<<'SQL'
            SELECT id, account_id, orchestrator_run_id, subject_person_id, legal_basis,
                   statutory_deadline_at, state, pitr_safe_after, rkn179_log_extract,
                   rkn179_act_node_id, created_at, completed_at
            FROM files.erasure_jobs
            WHERE account_id = ?::uuid AND id = ?::uuid
            SQL,
            [$accountId, $erasureJobId],
            false,
        );

        return $job !== null ? $this->hydrateJob($accountId, (array) $job) : null;
    }

    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool
    {
        $row = $this->database->connection('pgsql')->selectOne(
            <<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM files.erasure_jobs
                WHERE account_id = ?::uuid
                  AND subject_person_id = ?::uuid
                  AND state IN ('awaiting_pitr_horizon', 's3_purging')
            ) AS active
            SQL,
            [$accountId, $subjectPersonId],
            false,
        );

        return ($row?->active ?? false) === true;
    }

    public function createJobWithItems(array $jobData, array $items): array
    {
        $db = $this->database->connection('pgsql');
        $jobId = (string) ($jobData['id'] ?? Str::uuid7());

        return $db->transaction(static function (Connection $tx) use ($jobId, $jobData, $items): array {
            $job = $tx->selectOne(
                <<<'SQL'
                INSERT INTO files.erasure_jobs (
                    id, account_id, orchestrator_run_id, subject_person_id,
                    legal_basis, statutory_deadline_at, state, pitr_safe_after
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                    ?, ?::timestamptz, ?, ?::timestamptz
                )
                RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                          legal_basis, statutory_deadline_at, state, pitr_safe_after,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $jobId,
                    $jobData['account_id'],
                    $jobData['orchestrator_run_id'],
                    $jobData['subject_person_id'] ?? null,
                    $jobData['legal_basis'],
                    $jobData['statutory_deadline_at'],
                    $jobData['state'] ?? 'awaiting_pitr_horizon',
                    $jobData['pitr_safe_after'] ?? null,
                ],
                false,
            );

            foreach ($items as $item) {
                $tx->insert(
                    <<<'SQL'
                    INSERT INTO files.erasure_job_items (
                        id, account_id, erasure_job_id, target_type, target_id, state
                    ) VALUES (
                        ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, 'pending_eval'
                    )
                    ON CONFLICT (erasure_job_id, target_type, target_id) DO NOTHING
                    SQL,
                    [
                        (string) Str::uuid7(),
                        $jobData['account_id'],
                        $jobId,
                        $item['target_type'],
                        $item['target_id'],
                    ],
                );
            }

            return (array) $job;
        });
    }

    public function shredPhase1InTransaction(
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array {
        $db = $this->database->connection('pgsql');

        return $db->transaction(static function (Connection $tx) use (
            $accountId,
            $erasureJobId,
            $shredTargets,
            $blockedItems,
            $pitrSafeAfter,
        ): array {
            $lsn = null;

            if ($shredTargets !== []) {
                $lsnRow = $tx->selectOne('SELECT pg_catalog.pg_current_wal_lsn()::text AS lsn', [], false);
                $lsn = (string) ($lsnRow?->lsn ?? '0/0');

                $blobIds = [];
                $allTargetIds = [];
                foreach ($shredTargets as $target) {
                    $allTargetIds[] = $target['target_id'];
                    if ($target['target_type'] === 'blob_pointer') {
                        $blobIds[] = $target['target_id'];
                    }
                }

                if ($blobIds !== []) {
                    $tx->update(
                        <<<'SQL'
                        UPDATE files.blob_pointers
                        SET dek_wrapped = NULL,
                            dek_shred_lsn = ?::pg_lsn,
                            subject_person_ids = '{}'::uuid[],
                            search_hidden = true
                        WHERE account_id = ?::uuid
                          AND id = ANY(?::uuid[])
                        SQL,
                        [$lsn, $accountId, '{'.implode(',', $blobIds).'}'],
                    );
                }

                $tx->update(
                    <<<'SQL'
                    UPDATE files.erasure_job_items
                    SET state = 'dek_shredded',
                        dek_shred_lsn = ?::pg_lsn
                    WHERE account_id = ?::uuid
                      AND erasure_job_id = ?::uuid
                      AND target_id = ANY(?::uuid[])
                    SQL,
                    [$lsn, $accountId, $erasureJobId, '{'.implode(',', $allTargetIds).'}'],
                );
            }

            foreach ($blockedItems as $blocked) {
                $holdArray = '{'.implode(',', $blocked['blocking_hold_ids']).'}';
                if ($blocked['target_type'] === 'blob_pointer') {
                    // Quarantine under 152-FZ Art. 21(6) & 402-FZ Art. 29: hide from search/AI, preserve DEK & S3
                    $tx->update(
                        <<<'SQL'
                        UPDATE files.blob_pointers
                        SET search_hidden = true
                        WHERE account_id = ?::uuid AND id = ?::uuid
                        SQL,
                        [$accountId, $blocked['target_id']],
                    );
                }

                $tx->update(
                    <<<'SQL'
                    UPDATE files.erasure_job_items
                    SET state = 'blocked_by_legal_hold',
                        blocking_hold_ids = ?::uuid[]
                    WHERE account_id = ?::uuid
                      AND erasure_job_id = ?::uuid
                      AND target_type = ?
                      AND target_id = ?::uuid
                    SQL,
                    [$holdArray, $accountId, $erasureJobId, $blocked['target_type'], $blocked['target_id']],
                );
            }

            $jobState = match (true) {
                $shredTargets === [] && $blockedItems === [] => 'nothing_matched',
                $shredTargets === [] && $blockedItems !== [] => 'blocked_by_legal_hold',
                default => 'awaiting_pitr_horizon',
            };

            $updatedJob = $tx->selectOne(
                <<<'SQL'
                UPDATE files.erasure_jobs
                SET state = ?,
                    pitr_safe_after = ?::timestamptz,
                    completed_at = CASE WHEN ? = 'nothing_matched' THEN clock_timestamp() ELSE completed_at END
                WHERE account_id = ?::uuid AND id = ?::uuid
                RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                          legal_basis, statutory_deadline_at, state, pitr_safe_after,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $jobState,
                    $shredTargets !== [] ? $pitrSafeAfter?->format('Y-m-d H:i:s.uP') : null,
                    $jobState,
                    $accountId,
                    $erasureJobId,
                ],
                false,
            );

            $result = (array) $updatedJob;
            $result['dek_shred_lsn'] = $lsn;

            return $result;
        });
    }

    public function claimPitrReadyItems(DateTimeImmutable $now, string $pitrOldestRecoverableLsn, int $limit = 100): array
    {
        $db = $this->database->connection('pgsql');
        $nowIso = $now->format('Y-m-d H:i:s.uP');

        return $db->transaction(static function (Connection $tx) use ($nowIso, $pitrOldestRecoverableLsn, $limit): array {
            $rows = $tx->select(
                <<<'SQL'
                SELECT
                    i.id::text AS item_id,
                    i.account_id::text AS account_id,
                    i.erasure_job_id::text AS erasure_job_id,
                    i.target_type,
                    i.target_id::text AS target_id,
                    i.dek_shred_lsn::text AS dek_shred_lsn,
                    j.orchestrator_run_id::text AS orchestrator_run_id,
                    j.subject_person_id::text AS subject_person_id,
                    j.legal_basis,
                    j.pitr_safe_after::text AS pitr_safe_after,
                    bp.blob_id::text AS blob_id,
                    bp.company_id::text AS company_id,
                    bp.s3_disk,
                    bp.s3_object_key,
                    bp.s3_version_id,
                    bp.custody_verified_at::text AS custody_verified_at
                FROM files.erasure_job_items i
                JOIN files.erasure_jobs j
                  ON j.id = i.erasure_job_id
                 AND j.account_id = i.account_id
                JOIN files.blob_pointers bp
                  ON bp.account_id = i.account_id
                 AND bp.id = i.target_id
                WHERE i.state = 'dek_shredded'
                  AND i.dek_shred_lsn IS NOT NULL
                  AND bp.custody_verified_at IS NOT NULL
                  AND bp.s3_version_id IS NOT NULL
                  AND bp.s3_object_key IS NOT NULL
                  AND pg_catalog.pg_lsn(?) > i.dek_shred_lsn
                  AND j.pitr_safe_after IS NOT NULL
                  AND ?::timestamptz > j.pitr_safe_after
                  AND NOT EXISTS (
                      SELECT 1
                      FROM files.legal_holds h
                      WHERE h.account_id = i.account_id
                        AND h.status = 'active'
                        AND (
                            h.scope_id = i.target_id
                            OR (h.scope_type = 'entity_drive' AND h.scope_id = bp.owner_entity_id)
                        )
                  )
                ORDER BY i.id ASC
                LIMIT ?
                FOR UPDATE OF i SKIP LOCKED
                SQL,
                [$pitrOldestRecoverableLsn, $nowIso, max(1, $limit)],
                false,
            );

            return array_map(static fn (object $row): array => (array) $row, $rows);
        });
    }

    public function markItemS3Purged(string $accountId, string $itemId, DateTimeImmutable $purgedAt): void
    {
        $this->database->connection('pgsql')->update(
            <<<'SQL'
            UPDATE files.erasure_job_items
            SET state = 's3_purged',
                purged_at = ?::timestamptz
            WHERE account_id = ?::uuid AND id = ?::uuid
            SQL,
            [$purgedAt->format('Y-m-d H:i:s.uP'), $accountId, $itemId],
        );
    }

    public function completeJobWithRkn179(
        string $accountId,
        string $erasureJobId,
        array $logExtractJsonb,
        string $actNodeId,
        DateTimeImmutable $completedAt,
    ): array {
        $db = $this->database->connection('pgsql');

        return $db->transaction(static function (Connection $tx) use (
            $accountId,
            $erasureJobId,
            $logExtractJsonb,
            $actNodeId,
            $completedAt,
        ): array {
            $counts = $tx->selectOne(
                <<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE state = 'blocked_by_legal_hold') AS blocked_count,
                    COUNT(*) FILTER (WHERE state IN ('pending_eval', 'dek_shredded')) AS remaining_count
                FROM files.erasure_job_items
                WHERE account_id = ?::uuid AND erasure_job_id = ?::uuid
                SQL,
                [$accountId, $erasureJobId],
                false,
            );

            $remaining = (int) ($counts?->remaining_count ?? 0);
            $blocked = (int) ($counts?->blocked_count ?? 0);

            $finalState = match (true) {
                $remaining > 0 => 's3_purging',
                $blocked > 0 => 'partially_completed_blocked_by_hold',
                default => 'completed',
            };

            $row = $tx->selectOne(
                <<<'SQL'
                UPDATE files.erasure_jobs
                SET state = ?,
                    rkn179_log_extract = ?::jsonb,
                    rkn179_act_node_id = ?::uuid,
                    completed_at = CASE WHEN ? IN ('completed', 'partially_completed_blocked_by_hold')
                                        THEN ?::timestamptz ELSE completed_at END
                WHERE account_id = ?::uuid AND id = ?::uuid
                RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                          legal_basis, statutory_deadline_at, state, pitr_safe_after,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $finalState,
                    json_encode($logExtractJsonb, JSON_THROW_ON_ERROR),
                    $actNodeId,
                    $finalState,
                    $completedAt->format('Y-m-d H:i:s.uP'),
                    $accountId,
                    $erasureJobId,
                ],
                false,
            );

            return (array) $row;
        });
    }

    public function requeueBlockedItemsOnHoldReleased(string $accountId, string $holdId): int
    {
        return $this->database->connection('pgsql')->update(
            <<<'SQL'
            UPDATE files.erasure_job_items i
            SET state = 'pending_eval',
                blocking_hold_ids = array_remove(i.blocking_hold_ids, ?::uuid)
            WHERE i.account_id = ?::uuid
              AND i.state = 'blocked_by_legal_hold'
              AND ?::uuid = ANY(i.blocking_hold_ids)
              AND NOT EXISTS (
                  SELECT 1
                  FROM files.legal_holds h
                  WHERE h.account_id = i.account_id
                    AND h.id = ANY(array_remove(i.blocking_hold_ids, ?::uuid))
                    AND h.status = 'active'
              )
            SQL,
            [$holdId, $accountId, $holdId, $holdId],
        );
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function hydrateJob(string $accountId, array $job): array
    {
        $items = $this->database->connection('pgsql')->select(
            <<<'SQL'
            SELECT id, target_type, target_id, state, blocking_hold_ids, dek_shred_lsn, purged_at
            FROM files.erasure_job_items
            WHERE account_id = ?::uuid AND erasure_job_id = ?::uuid
            ORDER BY id ASC
            SQL,
            [$accountId, (string) $job['id']],
            false,
        );

        $job['items'] = array_map(static fn (object $item): array => (array) $item, $items);

        return $job;
    }
}
