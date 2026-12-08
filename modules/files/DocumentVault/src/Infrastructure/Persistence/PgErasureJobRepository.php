<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;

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
    ) {}

    public function findSubjectTargets(string $accountId, string $subjectPersonId): array
    {
        $rows = $this->inAccountTx($accountId, static fn (Connection $tx): array => $tx->select(
            <<<'SQL'
            SELECT
                target_id::text AS target_id,
                company_id::text AS company_id,
                owner_entity_id::text AS owner_entity_id,
                owner_entity_type,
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
        return $this->inAccountTx($accountId, function (Connection $tx) use ($accountId, $orchestratorRunId): ?array {
            $job = $tx->selectOne(
                <<<'SQL'
                SELECT id, account_id, orchestrator_run_id, subject_person_id, legal_basis,
                       statutory_deadline_at, state, pitr_safe_after, jcs_digest, idempotency_expires_at,
                       rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                FROM files.erasure_jobs
                WHERE account_id = ?::uuid AND orchestrator_run_id = ?::uuid
                SQL,
                [$accountId, $orchestratorRunId],
                false,
            );

            return $job !== null ? $this->hydrateJobInTx($tx, $accountId, (array) $job) : null;
        });
    }

    public function findById(string $accountId, string $erasureJobId): ?array
    {
        return $this->inAccountTx($accountId, function (Connection $tx) use ($accountId, $erasureJobId): ?array {
            $job = $tx->selectOne(
                <<<'SQL'
                SELECT id, account_id, orchestrator_run_id, subject_person_id, legal_basis,
                       statutory_deadline_at, state, pitr_safe_after, jcs_digest, idempotency_expires_at,
                       rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                FROM files.erasure_jobs
                WHERE account_id = ?::uuid AND id = ?::uuid
                SQL,
                [$accountId, $erasureJobId],
                false,
            );

            return $job !== null ? $this->hydrateJobInTx($tx, $accountId, (array) $job) : null;
        });
    }

    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool
    {
        return $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $subjectPersonId): bool {
            $row = $tx->selectOne(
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
        });
    }

    public function createJobWithItems(array $jobData, array $items): array
    {
        $accountId = (string) $jobData['account_id'];
        $jobId = (string) ($jobData['id'] ?? Str::uuid7());

        return $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $jobId, $jobData, $items): array {
            $job = $tx->selectOne(
                <<<'SQL'
                INSERT INTO files.erasure_jobs (
                    id, account_id, orchestrator_run_id, subject_person_id,
                    legal_basis, statutory_deadline_at, state, pitr_safe_after,
                    jcs_digest, idempotency_expires_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                    ?, ?::timestamptz, ?, ?::timestamptz,
                    ?, ?::timestamptz
                )
                RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                          legal_basis, statutory_deadline_at, state, pitr_safe_after,
                          jcs_digest, idempotency_expires_at,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $jobId,
                    $accountId,
                    $jobData['orchestrator_run_id'],
                    $jobData['subject_person_id'] ?? null,
                    $jobData['legal_basis'],
                    $jobData['statutory_deadline_at'],
                    $jobData['state'] ?? 'awaiting_pitr_horizon',
                    $jobData['pitr_safe_after'] ?? null,
                    $jobData['jcs_digest'] ?? null,
                    $jobData['idempotency_expires_at'] ?? null,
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
                        $accountId,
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
        return $this->inAccountTx($accountId, function (Connection $tx) use (
            $accountId,
            $erasureJobId,
            $shredTargets,
            $blockedItems,
            $pitrSafeAfter,
        ): array {
            return $this->applyPhase1EffectsInTx(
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
            $existingJob = $tx->selectOne(
                <<<'SQL'
                SELECT id, account_id, orchestrator_run_id, subject_person_id, legal_basis,
                       statutory_deadline_at, state, pitr_safe_after, jcs_digest, idempotency_expires_at,
                       rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                FROM files.erasure_jobs
                WHERE account_id = ?::uuid AND orchestrator_run_id = ?::uuid
                FOR UPDATE
                SQL,
                [$accountId, $normalizedRunId],
                false,
            );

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

                $hydrated = $this->hydrateJobInTx($tx, $accountId, (array) $existingJob);
                $hydrated['replayed'] = true;

                return $hydrated;
            }

            if ($idempotencyKey !== null) {
                $existingKey = $tx->selectOne(
                    <<<'SQL'
                    SELECT request_jcs_digest, response_payload, expires_at
                    FROM files.compliance_idempotency_keys
                    WHERE account_id = ?::uuid
                      AND operation_id = 'files.nodes.request_erasure'
                      AND idempotency_key = ?
                    FOR UPDATE
                    SQL,
                    [$accountId, $idempotencyKey],
                    false,
                );
                if ($existingKey !== null) {
                    if (new DateTimeImmutable((string) $existingKey->expires_at) <= $utcNow) {
                        throw DocumentVaultProblems::fromCode(
                            'idempotency_key_expired',
                            422,
                            detail: 'Erasure 30-day idempotency key has expired.',
                        );
                    }
                    if (! hash_equals((string) $existingKey->request_jcs_digest, $jcsDigest)) {
                        throw DocumentVaultProblems::fromCode(
                            'idempotency_payload_mismatch',
                            409,
                            detail: 'Idempotency key was already used with a divergent RFC 8785 JCS payload.',
                        );
                    }
                    $decoded = json_decode((string) $existingKey->response_payload, true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $decoded['replayed'] = true;

                        return $decoded;
                    }
                }
            }

            if ($normalizedSubjectId !== null) {
                $tx->selectOne(
                    'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['files:erasure_subject:'.strtolower($accountId).':'.$normalizedSubjectId],
                    false,
                );

                $activeRow = $tx->selectOne(
                    <<<'SQL'
                    SELECT EXISTS (
                        SELECT 1
                        FROM files.erasure_jobs
                        WHERE account_id = ?::uuid
                          AND subject_person_id = ?::uuid
                          AND state IN ('awaiting_pitr_horizon', 's3_purging')
                    ) AS active
                    SQL,
                    [$accountId, $normalizedSubjectId],
                    false,
                );
                if (($activeRow?->active ?? false) === true) {
                    throw DocumentVaultProblems::fromCode(
                        'erasure_already_in_progress',
                        409,
                        detail: 'An active erasure job is already in progress for this data subject.',
                    );
                }
            }

            // Enumerate all matching targets across all companies in the account inside this TX
            $targets = [];
            $seenKeys = [];
            if ($normalizedSubjectId !== null) {
                foreach ($enumerateSubjectTargets($accountId, $normalizedSubjectId) as $row) {
                    $tid = strtolower((string) $row['target_id']);
                    $type = (string) ($row['target_type'] ?? 'blob_pointer');
                    $key = $type.':'.$tid;
                    if (! isset($seenKeys[$key])) {
                        $seenKeys[$key] = true;
                        $targets[] = [
                            'target_type' => $type,
                            'target_id' => $tid,
                            'company_id' => strtolower((string) ($row['company_id'] ?? $defaultCompanyId)),
                            'node_id' => isset($row['node_id']) && $row['node_id'] !== null ? strtolower((string) $row['node_id']) : null,
                        ];
                    }
                }
            }

            if ($explicitNodeIds !== []) {
                $normalizedExplicit = array_values(array_unique(array_map(strtolower(...), $explicitNodeIds)));
                $nodeCompanyRows = $tx->select(
                    'SELECT node_id::text AS node_id, company_id::text AS company_id FROM files.resolve_node_companies_v1(?::uuid, ?::uuid[])',
                    [$accountId, '{'.implode(',', $normalizedExplicit).'}'],
                    false,
                );
                $nodeCompanyMap = [];
                foreach ($nodeCompanyRows as $row) {
                    $nodeCompanyMap[strtolower((string) $row->node_id)] = strtolower((string) $row->company_id);
                }

                foreach ($normalizedExplicit as $nodeId) {
                    $key = 'node:'.$nodeId;
                    if (! isset($seenKeys[$key])) {
                        $seenKeys[$key] = true;
                        $targets[] = [
                            'target_type' => 'node',
                            'target_id' => $nodeId,
                            'company_id' => $nodeCompanyMap[$nodeId] ?? strtolower($defaultCompanyId),
                            'node_id' => $nodeId,
                        ];
                    }
                }
            }

            // Acquire xact advisory locks on all target/node IDs in sorted order to serialize with concurrent PlaceLegalHoldAction
            $lockIds = [];
            foreach ($targets as $t) {
                $lockIds[$t['target_id']] = true;
                if ($t['node_id'] !== null) {
                    $lockIds[$t['node_id']] = true;
                }
            }
            $sortedLockIds = array_keys($lockIds);
            sort($sortedLockIds, SORT_STRING);
            foreach ($sortedLockIds as $lockId) {
                $tx->selectOne(
                    'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['files:erasure_hold:'.strtolower($accountId).':'.$lockId],
                    false,
                );
            }

            $jobId = (string) Str::uuid7();
            $initialState = $targets === [] ? 'nothing_matched' : 'awaiting_pitr_horizon';
            $jobRow = $tx->selectOne(
                <<<'SQL'
                INSERT INTO files.erasure_jobs (
                    id, account_id, orchestrator_run_id, subject_person_id,
                    legal_basis, statutory_deadline_at, state, jcs_digest, idempotency_expires_at,
                    completed_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                    ?, ?::timestamptz, ?, ?, ?::timestamptz,
                    CASE WHEN ? = 'nothing_matched' THEN clock_timestamp() ELSE NULL END
                )
                RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                          legal_basis, statutory_deadline_at, state, pitr_safe_after,
                          jcs_digest, idempotency_expires_at,
                          rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                SQL,
                [
                    $jobId,
                    $accountId,
                    $normalizedRunId,
                    $normalizedSubjectId,
                    $legalBasis,
                    $statutoryDeadlineAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
                    $initialState,
                    $jcsDigest,
                    $expiresAt->format('Y-m-d H:i:s.uP'),
                    $initialState,
                ],
                false,
            );

            if ($targets === []) {
                $result = (array) $jobRow;
                $result['items'] = [];
                $result['dek_shred_lsn'] = null;
                $result['replayed'] = false;

                if ($idempotencyKey !== null) {
                    $this->storeIdempotencyInTx($tx, $accountId, $idempotencyKey, $jcsDigest, $result, $expiresAt);
                }

                return $result;
            }

            foreach ($targets as $target) {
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
                        $accountId,
                        $jobId,
                        $target['target_type'],
                        $target['target_id'],
                    ],
                );
            }

            // Evaluate LegalHolds per target company inside this same TX (eliminates cross-company blindspot & TOCTOU)
            /** @var array<string, list<array{target_type: string, target_id: string}>> $evalByCompany */
            $evalByCompany = [];
            foreach ($targets as $target) {
                $cid = $target['company_id'];
                $evalByCompany[$cid][] = ['target_type' => $target['target_type'], 'target_id' => $target['target_id']];
                if ($target['node_id'] !== null && $target['node_id'] !== $target['target_id']) {
                    $evalByCompany[$cid][] = ['target_type' => 'node', 'target_id' => $target['node_id']];
                }
            }

            $holdResults = [];
            foreach ($evalByCompany as $targetCompanyId => $companyEvalTargets) {
                $companyResults = $evaluateCompanyHolds($accountId, $targetCompanyId, $companyEvalTargets);
                foreach ($companyEvalTargets as $evalTarget) {
                    $key = $evalTarget['target_type'].':'.$evalTarget['target_id'];
                    $evaluation = $companyResults[$key] ?? null;
                    if (! is_bool($evaluation['held'] ?? null)) {
                        throw new LogicException(sprintf(
                            'Phase 1 legal hold evaluation must return a boolean held decision for company %s and target %s.',
                            $targetCompanyId,
                            $key,
                        ));
                    }

                    $holdResults[$targetCompanyId][$key] = $evaluation;
                }
            }

            // Restore default company GUC context before Phase 1 writes
            $this->bindCompanyScope($tx, $accountId, $defaultCompanyId);

            $shredTargets = [];
            $blockedItems = [];
            foreach ($targets as $target) {
                $primaryKey = $target['target_type'].':'.$target['target_id'];
                $companyResults = $holdResults[$target['company_id']];
                $primaryEval = $companyResults[$primaryKey];
                $nodeEval = ($target['node_id'] !== null && $target['node_id'] !== $target['target_id'])
                    ? $companyResults['node:'.$target['node_id']]
                    : ['held' => false, 'hold_ids' => []];

                $blockingHoldIds = array_values(array_unique([
                    ...$primaryEval['hold_ids'],
                    ...$nodeEval['hold_ids'],
                ]));

                if ($primaryEval['held'] || $nodeEval['held'] || $blockingHoldIds !== []) {
                    $blockedItems[] = [
                        'target_type' => $target['target_type'],
                        'target_id' => $target['target_id'],
                        'company_id' => $target['company_id'],
                        'blocking_hold_ids' => $blockingHoldIds,
                    ];
                } else {
                    $shredTargets[] = [
                        'target_type' => $target['target_type'],
                        'target_id' => $target['target_id'],
                        'company_id' => $target['company_id'],
                    ];
                }
            }

            $pitrSafeAfter = $shredTargets !== []
                ? $utcNow->modify(sprintf('+%d hours', max(1, $pitrHorizonHours)))
                : null;

            $updated = $this->applyPhase1EffectsInTx(
                $tx,
                $accountId,
                $jobId,
                $shredTargets,
                $blockedItems,
                $pitrSafeAfter,
            );

            $hydrated = $this->hydrateJobInTx($tx, $accountId, $updated);
            $hydrated['dek_shred_lsn'] = $updated['dek_shred_lsn'];
            $hydrated['replayed'] = false;

            if ($idempotencyKey !== null) {
                $this->storeIdempotencyInTx($tx, $accountId, $idempotencyKey, $jcsDigest, $hydrated, $expiresAt);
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
        $trimmedLsn = trim($pitrOldestRecoverableLsn);
        if (preg_match('/\A[0-9a-fA-F]{1,8}\/[0-9a-fA-F]{1,8}\z/', $trimmedLsn) !== 1) {
            return [];
        }

        $remaining = max(1, $limit);
        $nowIso = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $db = $this->database->connection('pgsql');

        $tenants = $db->select(
            'SELECT account_id::text AS account_id, company_id::text AS company_id FROM files.list_pitr_pending_tenants_v1(?::uuid)',
            [$accountId],
            false,
        );

        $claimed = [];
        foreach ($tenants as $tenant) {
            if ($remaining <= 0) {
                break;
            }

            $tenantAccountId = (string) $tenant->account_id;
            $tenantCompanyId = (string) $tenant->company_id;

            $rows = $this->inAccountTx(
                $tenantAccountId,
                static function (Connection $tx) use ($tenantAccountId, $trimmedLsn, $nowIso, $remaining): array {
                    $selected = $tx->select(
                        <<<'SQL'
                        WITH claimable_items AS MATERIALIZED (
                            SELECT i.id, i.account_id, i.erasure_job_id, i.target_type, i.target_id,
                                   i.dek_shred_lsn, j.orchestrator_run_id, j.subject_person_id, j.legal_basis,
                                   j.pitr_safe_after, versions.pointer_ids
                            FROM files.erasure_job_items i
                            JOIN files.erasure_jobs j ON j.id = i.erasure_job_id AND j.account_id = i.account_id
                            CROSS JOIN LATERAL (
                                SELECT pg_catalog.array_agg(bp.id) AS pointer_ids
                                FROM files.blob_pointers bp
                                CROSS JOIN LATERAL (VALUES (COALESCE(bp.node_id, CASE
                                    WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id
                                    WHEN i.target_type = 'node' THEN i.target_id END))) AS target(node_id)
                                WHERE bp.account_id = i.account_id
                                  AND ((i.target_type = 'blob_pointer' AND bp.id = i.target_id)
                                    OR (i.target_type = 'node' AND (bp.node_id = i.target_id
                                        OR (bp.owner_entity_type = 'files.node' AND bp.owner_entity_id = i.target_id))))
                                HAVING pg_catalog.bool_and(
                                    bp.custody_verified_at IS NOT NULL
                                    AND bp.custody_receipt_version_id IS NOT NULL AND bp.custody_receipt_version_id <> ''
                                    AND bp.s3_version_id IS NOT NULL AND bp.custody_receipt_version_id = bp.s3_version_id
                                    AND bp.s3_disk IS NOT NULL AND bp.s3_disk = 'vaulter_s3'
                                    AND bp.s3_object_key IS NOT NULL AND bp.s3_object_key <> ''
                                    AND NOT EXISTS (
                                        SELECT 1
                                        FROM files.doc_legal_holds dh
                                        WHERE dh.company_id = bp.company_id
                                          AND dh.released_at IS NULL
                                          AND (dh.hold_until IS NULL OR dh.hold_until > pg_catalog.now())
                                          AND (
                                              (
                                                  target.node_id IS NOT NULL
                                                  AND dh.target_type = 'node'
                                                  AND (
                                                      dh.target_id = target.node_id
                                                      OR EXISTS (
                                                          SELECT 1
                                                          FROM files.v_node_ancestors a
                                                          WHERE a.tenant_id = dh.company_id
                                                            AND a.ancestor_id = dh.target_id
                                                            AND a.descendant_id = target.node_id
                                                      )
                                                  )
                                              )
                                              OR (
                                                  dh.target_type = 'drive'
                                                  AND target.node_id IS NOT NULL
                                                  AND EXISTS (
                                                      SELECT 1
                                                      FROM files.v_nodes n
                                                      WHERE n.tenant_id = dh.company_id
                                                        AND n.drive_id = dh.drive_id
                                                        AND n.id = target.node_id
                                                  )
                                              )
                                          )
                                    )
                                    AND NOT EXISTS (
                                        SELECT 1
                                        FROM files.legal_holds h
                                        WHERE h.account_id = i.account_id
                                          AND h.company_id = bp.company_id
                                          AND h.status = 'active'
                                          AND (
                                              h.scope_id = i.target_id
                                              OR h.scope_id = bp.id
                                              OR (
                                                  target.node_id IS NOT NULL
                                                  AND h.scope_type = 'node'
                                                  AND h.scope_id = target.node_id
                                              )
                                              OR (
                                                  target.node_id IS NOT NULL
                                                  AND h.scope_type = 'folder_subtree'
                                                  AND EXISTS (
                                                      SELECT 1
                                                      FROM files.v_node_ancestors a
                                                      WHERE a.tenant_id = h.company_id
                                                        AND a.ancestor_id = h.scope_id
                                                        AND a.descendant_id = target.node_id
                                                  )
                                              )
                                              OR (
                                                  h.scope_type = 'entity_drive'
                                                  AND (
                                                      h.scope_id = bp.owner_entity_id
                                                      OR (
                                                          target.node_id IS NOT NULL
                                                          AND EXISTS (
                                                              SELECT 1
                                                              FROM files.v_nodes n
                                                              WHERE n.tenant_id = h.company_id
                                                                AND n.drive_id = h.scope_id
                                                                AND n.id = target.node_id
                                                          )
                                                      )
                                                  )
                                              )
                                          )
                                    )
                                )
                            ) versions
                            WHERE i.account_id = ?::uuid
                              AND (i.state = 'dek_shredded' OR (i.state = 's3_purging' AND i.claimed_until < pg_catalog.now()))
                              AND ?::pg_lsn > i.dek_shred_lsn
                              AND LEAST(pg_catalog.now(), ?::timestamptz) > j.pitr_safe_after
                            ORDER BY i.id
                            LIMIT ?
                            FOR UPDATE OF i SKIP LOCKED
                        )
                        SELECT i.id::text AS item_id, i.account_id::text, i.erasure_job_id::text, i.target_type, i.target_id::text,
                               i.dek_shred_lsn::text, i.orchestrator_run_id::text, i.subject_person_id::text, i.legal_basis,
                               i.pitr_safe_after::text, bp.id::text AS blob_pointer_id, bp.blob_id::text, bp.company_id::text,
                               COALESCE(bp.node_id, CASE WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id
                                                        WHEN i.target_type = 'node' THEN i.target_id END)::text AS node_id,
                               bp.s3_disk, bp.s3_object_key, bp.s3_version_id, bp.custody_receipt_version_id, bp.custody_verified_at::text
                        FROM claimable_items i
                        CROSS JOIN LATERAL pg_catalog.unnest(i.pointer_ids) AS pointer(id)
                        JOIN files.blob_pointers bp ON bp.id = pointer.id AND bp.account_id = i.account_id
                        ORDER BY i.id, bp.id
                        SQL,
                        [$tenantAccountId, $trimmedLsn, $nowIso, $remaining],
                        false,
                    );

                    if ($selected === []) {
                        return [];
                    }

                    $leaseToken = (string) Str::uuid7();
                    $itemIds = array_values(array_unique(array_map(static fn (object $r): string => (string) $r->item_id, $selected)));
                    $jobIds = array_values(array_unique(array_map(static fn (object $r): string => (string) $r->erasure_job_id, $selected)));

                    $tx->update(
                        <<<'SQL'
                        UPDATE files.erasure_job_items
                        SET state = 's3_purging',
                            claim_lease_token = ?::uuid,
                            claimed_until = pg_catalog.clock_timestamp() + interval '5 minutes'
                        WHERE account_id = ?::uuid
                          AND id = ANY(?::uuid[])
                        SQL,
                        [$leaseToken, $tenantAccountId, '{'.implode(',', $itemIds).'}'],
                    );

                    $tx->update(
                        <<<'SQL'
                        UPDATE files.erasure_jobs
                        SET state = 's3_purging'
                        WHERE account_id = ?::uuid
                          AND id = ANY(?::uuid[])
                          AND state = 'awaiting_pitr_horizon'
                        SQL,
                        [$tenantAccountId, '{'.implode(',', $jobIds).'}'],
                    );

                    $out = [];
                    foreach ($selected as $row) {
                        $arr = (array) $row;
                        $arr['claim_lease_token'] = $leaseToken;
                        $out[] = $arr;
                    }

                    return $out;
                },
                $tenantCompanyId,
            );

            foreach ($rows as $row) {
                $claimed[] = $row;
            }
            $remaining -= count(array_unique(array_column($rows, 'item_id')));
        }

        return $claimed;
    }

    public function markItemS3Purged(
        string $accountId,
        string $itemId,
        DateTimeImmutable $purgedAt,
        ?string $claimLeaseToken = null,
    ): void {
        $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $itemId, $purgedAt, $claimLeaseToken): void {
            $purgedAtSql = $purgedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
            if ($claimLeaseToken !== null) {
                $affected = $tx->update(
                    <<<'SQL'
                    UPDATE files.erasure_job_items
                    SET state = 's3_purged',
                        purged_at = ?::timestamptz,
                        claim_lease_token = NULL,
                        claimed_until = NULL
                    WHERE account_id = ?::uuid
                      AND id = ?::uuid
                      AND state = 's3_purging'
                      AND claim_lease_token = ?::uuid
                    SQL,
                    [$purgedAtSql, $accountId, $itemId, $claimLeaseToken],
                );
                if ($affected !== 1) {
                    throw DocumentVaultProblems::fromCode(
                        'erasure_lease_lost',
                        409,
                        detail: 'Worker claim lease token mismatch or expired while marking S3 purge.',
                    );
                }

                return;
            }

            $tx->update(
                <<<'SQL'
                UPDATE files.erasure_job_items
                SET state = 's3_purged',
                    purged_at = ?::timestamptz,
                    claim_lease_token = NULL,
                    claimed_until = NULL
                WHERE account_id = ?::uuid AND id = ?::uuid
                SQL,
                [$purgedAtSql, $accountId, $itemId],
            );
        });
    }

    public function releaseItemClaimLease(
        string $accountId,
        string $itemId,
        ?string $claimLeaseToken = null,
    ): void {
        $this->inAccountTx($accountId, static function (Connection $tx) use ($accountId, $itemId, $claimLeaseToken): void {
            if ($claimLeaseToken !== null) {
                $tx->update(
                    <<<'SQL'
                    UPDATE files.erasure_job_items
                    SET state = 'dek_shredded',
                        claim_lease_token = NULL,
                        claimed_until = NULL
                    WHERE account_id = ?::uuid
                      AND id = ?::uuid
                      AND state = 's3_purging'
                      AND claim_lease_token = ?::uuid
                    SQL,
                    [$accountId, $itemId, $claimLeaseToken],
                );

                return;
            }

            $tx->update(
                <<<'SQL'
                UPDATE files.erasure_job_items
                SET state = 'dek_shredded',
                    claim_lease_token = NULL,
                    claimed_until = NULL
                WHERE account_id = ?::uuid
                  AND id = ?::uuid
                  AND state = 's3_purging'
                SQL,
                [$accountId, $itemId],
            );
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

        $this->inAccountTx($accountId, static function (Connection $tx) use (
            $accountId,
            $resolvedJobId,
            $actNodeId,
            $actDigest,
            $signedActDocument,
            $logExtractJsonb,
            $retainUntil,
        ): void {
            $tx->insert(
                <<<'SQL'
                INSERT INTO files.rkn179_destruction_acts (
                    id, account_id, erasure_job_id, act_node_id, act_digest_sha256,
                    signed_act, log_extract, retain_until
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?,
                    ?::jsonb, ?::jsonb, ?::timestamptz
                )
                SQL,
                [
                    (string) Str::uuid7(),
                    $accountId,
                    $resolvedJobId,
                    $actNodeId,
                    $actDigest,
                    json_encode($signedActDocument, JSON_THROW_ON_ERROR),
                    json_encode($logExtractJsonb, JSON_THROW_ON_ERROR),
                    $retainUntil,
                ],
            );
        });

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
            $lockedJob = $tx->selectOne(
                <<<'SQL'
                SELECT id, account_id, orchestrator_run_id, subject_person_id,
                       legal_basis, statutory_deadline_at, state, pitr_safe_after,
                       jcs_digest, idempotency_expires_at,
                       rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
                FROM files.erasure_jobs
                WHERE account_id = ?::uuid AND id = ?::uuid
                FOR UPDATE
                SQL,
                [$accountId, $erasureJobId],
                false,
            );

            if ($lockedJob === null) {
                throw new LogicException('Erasure job not found.');
            }

            if (in_array((string) $lockedJob->state, ['completed', 'partially_completed_blocked_by_hold'], true)) {
                return (array) $lockedJob;
            }

            $actExists = $tx->selectOne(
                <<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM files.rkn179_destruction_acts
                    WHERE account_id = ?::uuid
                      AND act_node_id = ?::uuid
                ) AS ok
                SQL,
                [$accountId, $actNodeId],
                false,
            );

            if (($actExists?->ok ?? false) !== true) {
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
     * @param list<array{target_type: string, target_id: string, company_id?: string}> $shredTargets
     * @param list<array{target_type: string, target_id: string, blocking_hold_ids: list<string>, company_id?: string}> $blockedItems
     * @return array<string, mixed>
     */
    private function applyPhase1EffectsInTx(
        Connection $tx,
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array {
        $lsn = null;

        if ($shredTargets !== []) {
            $lsnRow = $tx->selectOne('SELECT pg_catalog.pg_current_wal_lsn()::text AS lsn', [], false);
            $lsn = (string) ($lsnRow?->lsn ?? '0/0');

            $allTargetIds = [];
            /** @var array<string, array{blobs: list<string>, nodes: list<string>}> $byCompany */
            $byCompany = [];
            foreach ($shredTargets as $target) {
                $tid = $target['target_id'];
                $allTargetIds[] = $tid;
                $cid = $target['company_id'] ?? $this->resolveTargetCompanyInTx($tx, $accountId, $target['target_type'], $tid);
                $byCompany[$cid] ??= ['blobs' => [], 'nodes' => []];
                if ($target['target_type'] === 'blob_pointer') {
                    $byCompany[$cid]['blobs'][] = $tid;
                } else {
                    $byCompany[$cid]['nodes'][] = $tid;
                }
            }

            foreach ($byCompany as $companyId => $group) {
                $this->bindCompanyScope($tx, $accountId, $companyId);
                if ($group['blobs'] !== []) {
                    $tx->update(
                        <<<'SQL'
                        UPDATE files.blob_pointers
                        SET dek_wrapped = NULL,
                            dek_shred_lsn = ?::pg_lsn,
                            subject_person_ids = '{}'::uuid[],
                            search_hidden = true
                        WHERE account_id = ?::uuid
                          AND company_id = ?::uuid
                          AND id = ANY(?::uuid[])
                        SQL,
                        [$lsn, $accountId, $companyId, '{'.implode(',', $group['blobs']).'}'],
                    );
                }
                if ($group['nodes'] !== []) {
                    $nodeArr = '{'.implode(',', $group['nodes']).'}';
                    $tx->update(
                        <<<'SQL'
                        UPDATE files.blob_pointers
                        SET dek_wrapped = NULL,
                            dek_shred_lsn = ?::pg_lsn,
                            subject_person_ids = '{}'::uuid[],
                            search_hidden = true
                        WHERE account_id = ?::uuid
                          AND company_id = ?::uuid
                          AND (
                              node_id = ANY(?::uuid[])
                              OR (owner_entity_type = 'files.node' AND owner_entity_id = ANY(?::uuid[]))
                          )
                        SQL,
                        [$lsn, $accountId, $companyId, $nodeArr, $nodeArr],
                    );
                }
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
            $tid = $blocked['target_id'];
            $cid = $blocked['company_id'] ?? $this->resolveTargetCompanyInTx($tx, $accountId, $blocked['target_type'], $tid);
            $this->bindCompanyScope($tx, $accountId, $cid);
            $holdArray = '{'.implode(',', $blocked['blocking_hold_ids']).'}';

            if ($blocked['target_type'] === 'blob_pointer') {
                // Quarantine under 152-FZ Art. 21(6) & 402-FZ Art. 29: hide from search/AI, preserve DEK & S3
                $tx->update(
                    <<<'SQL'
                    UPDATE files.blob_pointers
                    SET search_hidden = true
                    WHERE account_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid
                    SQL,
                    [$accountId, $cid, $tid],
                );
            } else {
                $tx->update(
                    <<<'SQL'
                    UPDATE files.blob_pointers
                    SET search_hidden = true
                    WHERE account_id = ?::uuid
                      AND company_id = ?::uuid
                      AND (
                          node_id = ?::uuid
                          OR (owner_entity_type = 'files.node' AND owner_entity_id = ?::uuid)
                      )
                    SQL,
                    [$accountId, $cid, $tid, $tid],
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
                [$holdArray, $accountId, $erasureJobId, $blocked['target_type'], $tid],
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
                      jcs_digest, idempotency_expires_at,
                      rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
            SQL,
            [
                $jobState,
                $shredTargets !== [] ? $pitrSafeAfter?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP') : null,
                $jobState,
                $accountId,
                $erasureJobId,
            ],
            false,
        );

        $result = (array) $updatedJob;
        $result['dek_shred_lsn'] = $lsn;

        return $result;
    }

    private function resolveTargetCompanyInTx(Connection $tx, string $accountId, string $targetType, string $targetId): string
    {
        if ($targetType === 'node') {
            $row = $tx->selectOne(
                'SELECT company_id::text AS company_id FROM files.resolve_node_companies_v1(?::uuid, ?::uuid[]) LIMIT 1',
                [$accountId, '{'.$targetId.'}'],
                false,
            );
            if ($row !== null && isset($row->company_id)) {
                return (string) $row->company_id;
            }
        }

        $existingCompany = $tx->selectOne("SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') AS cid", [], false);

        return is_string($existingCompany?->cid) && $existingCompany->cid !== '' ? $existingCompany->cid : $accountId;
    }

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    private function inAccountTx(string $accountId, callable $work, ?string $companyId = null, ?string $actorId = null): mixed
    {
        $db = $this->database->connection('pgsql');
        $resolvedCompany = $companyId ?? $accountId;

        return $db->transaction(function (Connection $tx) use ($accountId, $resolvedCompany, $actorId, $work): mixed {
            $this->bindCompanyScope($tx, $accountId, $resolvedCompany, $actorId);

            return $work($tx);
        });
    }

    private function bindCompanyScope(Connection $tx, string $accountId, string $companyId, ?string $actorId = null): void
    {
        $tx->selectOne(
            <<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_mode', 'company', true),
                   pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                   pg_catalog.set_config('flexcrm.actor_id', ?, true),
                   pg_catalog.set_config('vaulter.tenant_id', ?, true)
            SQL,
            [$accountId, $companyId, '{'.$companyId.'}', $actorId ?? '', $companyId],
            false,
        );
    }

    /**
     * @param array<string, mixed> $responsePayload
     */
    private function storeIdempotencyInTx(
        Connection $tx,
        string $accountId,
        string $idempotencyKey,
        string $jcsDigest,
        array $responsePayload,
        DateTimeImmutable $expiresAt,
    ): void {
        $tx->insert(
            <<<'SQL'
            INSERT INTO files.compliance_idempotency_keys (
                id, account_id, operation_id, idempotency_key,
                request_jcs_digest, response_payload, expires_at
            ) VALUES (
                ?::uuid, ?::uuid, 'files.nodes.request_erasure', ?, ?, ?::jsonb, ?::timestamptz
            )
            ON CONFLICT (account_id, operation_id, idempotency_key) DO UPDATE
            SET request_jcs_digest = EXCLUDED.request_jcs_digest,
                response_payload = EXCLUDED.response_payload,
                expires_at = EXCLUDED.expires_at
            SQL,
            [
                (string) Str::uuid7(),
                $accountId,
                $idempotencyKey,
                $jcsDigest,
                json_encode($responsePayload, JSON_THROW_ON_ERROR),
                $expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            ],
        );
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function hydrateJobInTx(Connection $tx, string $accountId, array $job): array
    {
        $items = $tx->select(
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
