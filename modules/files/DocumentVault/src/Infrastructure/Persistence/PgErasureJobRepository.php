<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\ComplianceReceipts;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\ComplianceTransaction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\ErasureJobRows;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\ErasureTargets;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\KeyErasure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PurgeLeases;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Configuration\DatabaseOptions;

/**
 * PostgreSQL 19 repository for 152-FZ two-phase erasure jobs, GIN subject enumeration,
 * atomic Phase 1 DEK crypto-shredding (`pg_current_wal_lsn()`), fenced Phase 2 S12 PITR purge
 * claims, RKN Order No. 179 WORM act persistence, and transactional outbox publication (`S06`, `S08`, `S12`).
 */
final readonly class PgErasureJobRepository implements ErasureJobRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
        private DatabaseOptions $tables = new DatabaseOptions(),
    ) {}

    public function findSubjectTargets(string $accountId, string $subjectPersonId): array
    {
        $rows = $this->inAccountTx($accountId, static fn (Connection $tx): array => $tx->select(
            <<<'SQL'
            SELECT
                target_id::text AS target_id,
                company_id::text AS company_id,
                node_id::text AS node_id
            FROM files.find_subject_blob_targets_v1(?::uuid, ?::uuid)
            SQL,
            [$accountId, $subjectPersonId],
            false,
        ));

        $targets = [];
        foreach ($rows as $row) {
            $targets[] = [
                'target_type' => 'blob_pointer',
                'target_id' => (string) $row->target_id,
                'company_id' => (string) $row->company_id,
                'node_id' => $row->node_id !== null ? (string) $row->node_id : null,
            ];
        }

        return $targets;
    }

    public function findByOrchestratorRunId(string $accountId, string $orchestratorRunId): ?array
    {
        return $this->find($accountId, 'orchestrator_run_id', $orchestratorRunId);
    }

    public function findById(string $accountId, string $erasureJobId): ?array
    {
        return $this->find($accountId, 'id', $erasureJobId);
    }

    private function find(string $accountId, string $column, string $value): ?array
    {
        return $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $column, $value): ?array {
            $rows = new ErasureJobRows($tx, $accountId);

            return $rows->withItems($rows->jobs()->where($column, $value)->first());
        });
    }

    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool
    {
        return $this->inAccountTx($accountId, static fn (Connection $tx): bool =>
            (new ErasureJobRows($tx, $accountId))->activeFor($subjectPersonId));
    }

    public function createJobWithItems(array $jobData, array $items): array
    {
        $accountId = $jobData['account_id'];

        return $this->inAccountTx($accountId, static fn (Connection $tx): array =>
            (array) (new ErasureJobRows($tx, $accountId))->create($jobData, $items));
    }

    public function shredPhase1InTransaction(
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array {
        return $this->inAccountTx($accountId, function (Connection $tx) use (
            $accountId,
            $erasureJobId,
            $shredTargets,
            $blockedItems,
            $pitrSafeAfter,
        ): array {
            return KeyErasure::apply(
                $tx,
                $accountId,
                $erasureJobId,
                $shredTargets,
                $blockedItems,
                $pitrSafeAfter,
            );
        });
    }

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
    ): array {
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));
        $expiresAt = $utcNow->modify('+30 days');
        $normalizedRunId = strtolower($orchestratorRunId);
        $normalizedSubjectId = $subjectPersonId !== null ? strtolower($subjectPersonId) : null;

        return $this->inAccountTx($accountId, function (Connection $tx) use (
            $accountId,
            $defaultCompanyId,
            $normalizedRunId,
            $normalizedSubjectId,
            $explicitNodeIds,
            $legalBasis,
            $statutoryDeadlineAt,
            $pitrHorizonHours,
            $jcsDigest,
            $idempotencyKey,
            $utcNow,
            $expiresAt,
            $enumerateSubjectTargets,
            $evaluateCompanyHolds,
        ): array {
            // Serialize concurrent Phase 1 attempts for the same orchestrator_run_id
            $tx->selectOne(
                'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['files:erasure_run:'.strtolower($accountId).':'.$normalizedRunId],
                false,
            );

            // 30d JCS Idempotency verification by orchestrator_run_id
            $rows = new ErasureJobRows($tx, $accountId);
            $existingJob = $rows->jobs()->where('orchestrator_run_id', $normalizedRunId)->lockForUpdate()->first();
            if ($existingJob !== null) {
                $existingExpiresAt = $existingJob->idempotency_expires_at !== null
                    ? new DateTimeImmutable((string) $existingJob->idempotency_expires_at)
                    : (new DateTimeImmutable((string) $existingJob->created_at))->modify('+30 days');

                if ($existingExpiresAt <= $utcNow) {
                    throw DocumentVaultProblems::fromCode(
                        'idempotency_key_expired',
                        422,
                        detail: 'Erasure 30-day idempotency window has expired.',
                    );
                }

                $storedDigest = (string) ($existingJob->jcs_digest ?? '');
                if ($storedDigest === '' || ! hash_equals($storedDigest, $jcsDigest)) {
                    throw DocumentVaultProblems::fromCode(
                        'idempotency_payload_mismatch',
                        409,
                        detail: 'orchestrator_run_id was already used with a divergent RFC 8785 JCS payload.',
                    );
                }

                $hydrated = $rows->withItems($existingJob);
                $hydrated['replayed'] = true;

                return $hydrated;
            }

            if ($idempotencyKey !== null) {
                $replay = ComplianceReceipts::replay($tx, $accountId, ComplianceReceipts::ERASURE,
                    $idempotencyKey, $jcsDigest, $utcNow);
                if ($replay !== null) {
                    $replay['replayed'] = true;

                    return $replay;
                }
            }

            if ($normalizedSubjectId !== null) {
                $tx->selectOne(
                    'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['files:erasure_subject:'.strtolower($accountId).':'.$normalizedSubjectId],
                    false,
                );

                if ($rows->activeFor($normalizedSubjectId)) {
                    throw DocumentVaultProblems::fromCode(
                        'erasure_already_in_progress',
                        409,
                        detail: 'An active erasure job is already in progress for this data subject.',
                    );
                }
            }

            $targets = ErasureTargets::collect($tx, $accountId, $defaultCompanyId, $normalizedSubjectId,
                $explicitNodeIds, $enumerateSubjectTargets);
            $jobRow = $rows->create([
                'orchestrator_run_id' => $normalizedRunId,
                'subject_person_id' => $normalizedSubjectId,
                'legal_basis' => $legalBasis,
                'statutory_deadline_at' => $statutoryDeadlineAt->format('Y-m-d H:i:s.uP'),
                'state' => $targets === [] ? 'nothing_matched' : 'awaiting_pitr_horizon',
                'jcs_digest' => $jcsDigest,
                'idempotency_expires_at' => $expiresAt->format('Y-m-d H:i:s.uP'),
            ], $targets, completeEmpty: true);

            if ($targets === []) {
                $result = (array) $jobRow;
                $result['items'] = [];
                $result['dek_shred_lsn'] = null;
                $result['replayed'] = false;

                if ($idempotencyKey !== null) {
                    ComplianceReceipts::store($tx, $accountId, ComplianceReceipts::ERASURE, $idempotencyKey, $jcsDigest, $result, $expiresAt);
                }

                return $result;
            }

            [$shredTargets, $blockedItems] = ErasureTargets::classify($accountId, $targets, $evaluateCompanyHolds);
            ComplianceTransaction::bind($tx, $accountId, $defaultCompanyId);

            $pitrSafeAfter = $shredTargets !== []
                ? $utcNow->modify(sprintf('+%d hours', max(1, $pitrHorizonHours)))
                : null;

            $updated = KeyErasure::apply(
                $tx,
                $accountId,
                $jobRow->id,
                $shredTargets,
                $blockedItems,
                $pitrSafeAfter,
            );

            $hydrated = $rows->withItems((object) $updated);
            $hydrated['dek_shred_lsn'] = $updated['dek_shred_lsn'];
            $hydrated['replayed'] = false;

            if ($idempotencyKey !== null) {
                ComplianceReceipts::store($tx, $accountId, ComplianceReceipts::ERASURE, $idempotencyKey, $jcsDigest, $hydrated, $expiresAt);
            }

            return $hydrated;
        }, $defaultCompanyId, $actorUserId);
    }

    public function claimPitrReadyItems(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
        ?string $accountId = null,
    ): array {
        return (new PurgeLeases($this->database, $this->tables))->claim($now, $pitrOldestRecoverableLsn, $limit, $accountId);
    }

    public function markItemS3Purged(
        string $accountId,
        string $itemId,
        DateTimeImmutable $purgedAt,
        ?string $claimLeaseToken = null,
    ): void {
        $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $itemId, $purgedAt, $claimLeaseToken): void {
            PurgeLeases::finish($tx, $accountId, $itemId, $claimLeaseToken, $purgedAt);
        });
    }

    public function releaseItemClaimLease(
        string $accountId,
        string $itemId,
        ?string $claimLeaseToken = null,
    ): void {
        $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $itemId, $claimLeaseToken): void {
            PurgeLeases::finish($tx, $accountId, $itemId, $claimLeaseToken, null);
        });
    }

    public function persistRkn179Act(
        string $accountId,
        array $signedActDocument,
        array $logExtractJsonb,
        ?string $erasureJobId = null,
    ): string {
        $actNodeId = (string) Str::uuid7();
        $retainUntil = (string) ($signedActDocument['retain_until'] ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+3 years')->format(DATE_ATOM));
        $actDigest = (string) ($signedActDocument['signature']['digest_jcs_sha256'] ?? hash('sha256', json_encode($signedActDocument, JSON_THROW_ON_ERROR)));
        $resolvedJobId = $erasureJobId ?? (isset($signedActDocument['erasure_job_id']) && $signedActDocument['erasure_job_id'] !== '' ? (string) $signedActDocument['erasure_job_id'] : null);

        $this->inAccountTx($accountId, static fn (Connection $tx): bool => $tx->table('files.rkn179_destruction_acts')
            ->insert([
                'id' => (string) Str::uuid7(),
                'account_id' => $accountId,
                'erasure_job_id' => $resolvedJobId,
                'act_node_id' => $actNodeId,
                'act_digest_sha256' => $actDigest,
                'signed_act' => json_encode($signedActDocument, JSON_THROW_ON_ERROR),
                'log_extract' => json_encode($logExtractJsonb, JSON_THROW_ON_ERROR),
                'retain_until' => $retainUntil,
            ]));

        return $actNodeId;
    }

    public function completeJobWithRkn179(
        string $accountId,
        string $erasureJobId,
        array $logExtractJsonb,
        string $actNodeId,
        DateTimeImmutable $completedAt,
    ): array {
        return $this->inAccountTx($accountId, function (Connection $tx) use (
            $accountId,
            $erasureJobId,
            $logExtractJsonb,
            $actNodeId,
            $completedAt,
        ): array {
            $rows = new ErasureJobRows($tx, $accountId);
            $lockedJob = $rows->jobs()->where('id', $erasureJobId)->lockForUpdate()->first();
            if ($lockedJob === null) {
                throw new LogicException('Erasure job not found.');
            }

            if (in_array((string) $lockedJob->state, ['completed', 'partially_completed_blocked_by_hold'], true)) {
                return (array) $lockedJob;
            }

            $actExists = $tx->table('files.rkn179_destruction_acts')->useWritePdo()
                ->where(['account_id' => $accountId, 'act_node_id' => $actNodeId])->exists();
            if (! $actExists) {
                throw new LogicException('RKN No. 179 destruction act must be persisted before completing erasure job.');
            }

            $counts = $tx->selectOne(
                <<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE state = 'blocked_by_legal_hold') AS blocked_count,
                    COUNT(*) FILTER (WHERE state IN ('pending_eval', 'dek_shredded', 's3_purging')) AS remaining_count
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

            $utcCompletedAt = $completedAt->setTimezone(new DateTimeZone('UTC'));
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
                          jcs_digest, idempotency_expires_at,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $finalState,
                    json_encode($logExtractJsonb, JSON_THROW_ON_ERROR),
                    $actNodeId,
                    $finalState,
                    $utcCompletedAt->format('Y-m-d H:i:s.uP'),
                    $accountId,
                    $erasureJobId,
                ],
                false,
            );

            $result = (array) $row;

            if (in_array($finalState, ['completed', 'partially_completed_blocked_by_hold'], true)) {
                $envelope = $this->outbox->buildEnvelope(
                    eventId: (string) Str::uuid7(),
                    eventType: 'files.erasure.completed.v1',
                    producerCell: 'files',
                    routingScope: 'intra_account',
                    accountId: $accountId,
                    scopeId: null,
                    originScopeType: 'entity',
                    originScopeId: $erasureJobId,
                    actorType: 'system',
                    actorId: null,
                    activeRoleId: null,
                    orderingKey: 'files:erasure_job:'.$erasureJobId,
                    orderingSeq: 1,
                    revision: 1,
                    traceparent: null,
                    payload: [
                        'erasure_job_id' => $erasureJobId,
                        'orchestrator_run_id' => (string) $result['orchestrator_run_id'],
                        'account_id' => $accountId,
                        'subject_person_id' => $result['subject_person_id'] !== null ? (string) $result['subject_person_id'] : null,
                        'state' => $finalState,
                        'rkn179_act_node_id' => $actNodeId,
                        'completed_at' => $utcCompletedAt->format(DATE_ATOM),
                    ],
                    occurredAt: $utcCompletedAt,
                );

                if ($this->outbox->write($tx, $envelope, ['central', 'events_audit', 'feed'])->eventId !== $envelope->eventId) {
                    throw new LogicException('Outbox receipt mismatch for files.erasure.completed.v1.');
                }
            }

            return $result;
        });
    }

    public function requeueBlockedItemsOnHoldReleased(string $accountId, string $holdId): int
    {
        return $this->inAccountTx($accountId, static fn (Connection $tx): int => $tx->update(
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
        ));
    }

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    private function inAccountTx(string $accountId, callable $work, ?string $companyId = null, ?string $actorId = null): mixed
    {
        return (new ComplianceTransaction($this->database))->run($accountId, $companyId ?? $accountId, $work, $actorId);
    }
}
