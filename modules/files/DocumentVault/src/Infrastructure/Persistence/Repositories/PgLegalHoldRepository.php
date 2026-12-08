<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;

final readonly class PgLegalHoldRepository implements LegalHoldRepository
{
    public function __construct(
        private DatabaseManager $database,
        private ?VaulterDatabase $vaulter = null,
        private ?OfficeFilesTransactionContext $transaction = null,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
        if ($this->vaulter === null) {
            throw new LogicException('VaulterDatabase is required for blocksDeletion().');
        }
        $db = $this->vaulter->connection();
        if ($db->getDriverName() !== 'pgsql' || $db->transactionLevel() < 1) {
            throw new LogicException('Deletion requires an active PostgreSQL transaction.');
        }

        $context = $db->selectOne(<<<'SQL'
            SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') AS company,
                   NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '') AS tenant,
                   coalesce(CAST(? AS uuid) = ANY(NULLIF(
                       pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[]), false) AS visible
            SQL, [$company], false);
        if ($context?->company !== $company || $context?->tenant !== $company || $context?->visible !== true) {
            throw new LogicException('Deletion requires matching transaction-local company and tenant.');
        }

        if ($nodes === []) {
            return $db->table('files.doc_legal_holds')->useWritePdo()->where('company_id', $company)
                ->where('drive_id', $drive)->whereNull('released_at')->exists();
        }

        // The upstream guard supplies a node ID for a revision deletion. A hold on
        // any revision of that node therefore blocks the operation conservatively.
        return $db->selectOne(<<<'SQL'
            WITH targets AS (SELECT unnest(CAST(? AS uuid[])) AS id)
            SELECT EXISTS (
                SELECT 1 FROM files.doc_legal_holds h
                WHERE h.company_id = ? AND h.drive_id = ? AND h.released_at IS NULL
                AND (
                    h.target_type = 'drive'
                    OR EXISTS (
                        SELECT 1 FROM files.v_node_ancestors a JOIN targets t
                            ON t.id IN (a.ancestor_id, a.descendant_id)
                        WHERE (a.tenant_id, a.drive_id) = (h.company_id, h.drive_id)
                          AND h.target_type = 'node'
                          AND (a.ancestor_id, a.descendant_id) IN ((h.target_id, t.id), (t.id, h.target_id))
                    )
                    OR EXISTS (
                        SELECT 1 FROM files.v_file_revisions r
                        JOIN files.v_files f ON (f.tenant_id, f.id) = (r.tenant_id, r.file_id)
                        JOIN files.v_node_ancestors a ON (a.tenant_id, a.descendant_id) = (f.tenant_id, f.node_id)
                        JOIN targets t ON t.id = a.ancestor_id
                        WHERE h.target_type = 'file_revision' AND r.id = h.target_id
                          AND (a.tenant_id, a.drive_id) = (h.company_id, h.drive_id)
                    )
                )
            ) AS blocked
            SQL, ['{'.implode(',', $nodes).'}', $company, $drive], false)?->blocked !== false;
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        if ($this->transaction === null) {
            throw new LogicException('OfficeFilesTransactionContext is required for place().');
        }
        $id = (string) Str::uuid7();
        try {
            $this->transaction->run($this->database->connection('pgsql'), $scope, static function (Connection $db) use ($scope, $hold, $id): void {
                $db->table('files.doc_legal_holds')->insert([
                    'id' => $id,
                    'company_id' => $scope->scopeId,
                    'drive_id' => $hold->drive,
                    'target_type' => $hold->targetType,
                    'target_id' => $hold->target,
                    'basis_code' => $hold->basis,
                    'case_reference' => $hold->caseReference,
                    'reporting_year' => $hold->year,
                    'retention_years' => $hold->retentionYears,
                    'hold_until' => $hold->until?->format('Y-m-d H:i:s.uP'),
                    'placed_by_user_id' => $scope->actorId,
                ]);
            });
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '55P03') {
                throw new ConcurrentUpdateException($failure);
            }
            throw $failure;
        }

        return $id;
    }

    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        return $this->inTenantTx(
            $accountId,
            $accountId,
            fn (Connection $tx): bool => $this->consumeConfirmationInTx(
                $tx,
                $accountId,
                $actorUserId,
                $operationId,
                $payloadDigest,
                $confirmationToken,
                $now,
            ),
            $actorUserId,
        );
    }

    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $resolvedDigest = $jcsDigest ?? 'jcs-sha256-v1:'.hash('sha256', json_encode([
            'account_id' => strtolower($accountId),
            'company_id' => strtolower($companyId),
            'scope_type' => $scopeType,
            'scope_id' => strtolower($scopeId),
            'hold_category' => $holdCategory,
            'legal_basis_code' => $legalBasisCode,
            'reason' => $reason,
            'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'external_ref' => $externalRef,
        ], JSON_THROW_ON_ERROR));

        return $this->inTenantTx($accountId, $companyId, function (Connection $tx) use (
            $accountId,
            $companyId,
            $scopeType,
            $scopeId,
            $holdCategory,
            $legalBasisCode,
            $reason,
            $placedByUserId,
            $retainUntil,
            $externalRef,
            $idempotencyKey,
            $resolvedDigest,
            $referenceNow,
            $activeRoleId,
            $traceparent,
            $confirmationToken,
        ): array {
            if ($idempotencyKey !== null) {
                $replay = $this->checkIdempotencyInTx(
                    $tx,
                    $accountId,
                    'files.legal_hold.place',
                    $idempotencyKey,
                    $resolvedDigest,
                    $referenceNow,
                );
                if ($replay !== null) {
                    return $replay;
                }
            }

            if ($confirmationToken !== null
                && ! $this->consumeConfirmationInTx(
                    $tx,
                    $accountId,
                    $placedByUserId,
                    'files.legal_hold.place',
                    $resolvedDigest,
                    $confirmationToken,
                    $referenceNow,
                )) {
                throw DocumentVaultProblems::fromCode(
                    'confirmation_required',
                    428,
                    detail: 'Valid unconsumed HITL confirmation ticket bound to actor and payload is required.',
                );
            }

            // Serialize with Phase 1 DEK shredding on the same target (S09 xact advisory lock)
            $tx->selectOne(
                'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['files:erasure_hold:'.strtolower($accountId).':'.strtolower($scopeId)],
                false,
            );

            $erased = $tx->selectOne(
                <<<'SQL'
                SELECT (
                    EXISTS (
                        SELECT 1 FROM files.erasure_job_items eji
                        WHERE eji.account_id = ?::uuid
                          AND eji.target_id = ?::uuid
                          AND eji.state IN ('dek_shredded', 's3_purging', 's3_purged')
                    )
                    OR EXISTS (
                        SELECT 1 FROM files.blob_pointers bp
                        WHERE bp.account_id = ?::uuid
                          AND (
                              bp.id = ?::uuid
                              OR bp.node_id = ?::uuid
                              OR (bp.owner_entity_type = 'files.node' AND bp.owner_entity_id = ?::uuid)
                          )
                          AND bp.dek_shred_lsn IS NOT NULL
                    )
                ) AS already_erased
                SQL,
                [$accountId, $scopeId, $accountId, $scopeId, $scopeId, $scopeId],
                false,
            );

            if (($erased?->already_erased ?? false) === true) {
                throw DocumentVaultProblems::fromCode(
                    'target_already_erased',
                    410,
                    detail: 'Cannot place legal hold on an already crypto-shredded or purged target.',
                );
            }

            $id = (string) Str::uuid7();
            $row = $tx->selectOne(
                <<<'SQL'
                INSERT INTO files.legal_holds (
                    id, account_id, company_id, scope_type, scope_id,
                    hold_category, legal_basis_code, reason, external_ref,
                    status, placed_by_user_id, retain_until
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid,
                    ?, ?, ?, ?,
                    'active', ?::uuid, ?::timestamptz
                )
                RETURNING id, account_id, company_id, scope_type, scope_id,
                          hold_category, legal_basis_code, reason, external_ref,
                          status, placed_by_user_id, placed_at, retain_until
                SQL,
                [
                    $id,
                    $accountId,
                    $companyId,
                    $scopeType,
                    $scopeId,
                    $holdCategory,
                    $legalBasisCode,
                    $reason,
                    $externalRef,
                    $placedByUserId,
                    $retainUntil?->format('Y-m-d H:i:s.uP'),
                ],
                false,
            );

            $result = (array) $row;

            $this->publishOutboxEvent(
                tx: $tx,
                eventType: 'files.legal_hold.placed.v1',
                accountId: $accountId,
                companyId: $companyId,
                holdId: $id,
                actorUserId: $placedByUserId,
                activeRoleId: $activeRoleId,
                traceparent: $traceparent,
                orderingSeq: 1,
                revision: 1,
                occurredAt: $referenceNow,
                payload: [
                    'legal_hold_id' => $id,
                    'account_id' => $accountId,
                    'company_id' => $companyId,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                    'hold_category' => $holdCategory,
                    'legal_basis_code' => $legalBasisCode,
                    'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                    'placed_by_user_id' => $placedByUserId,
                ],
                consumers: ['events_audit', 'crm', 'files'],
            );

            if ($idempotencyKey !== null) {
                $this->storeIdempotencyInTx(
                    $tx,
                    $accountId,
                    'files.legal_hold.place',
                    $idempotencyKey,
                    $resolvedDigest,
                    $result,
                    $referenceNow->modify('+7 days'),
                );
            }

            return $result;
        }, $placedByUserId);
    }

    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $results = [];
        $targetTypes = [];
        $targetIds = [];
        foreach ($targets as $target) {
            $type = $target['target_type'];
            $id = strtolower($target['target_id']);
            $key = $type.':'.$id;
            $results[$key] = [
                'held' => false,
                'hold_ids' => [],
                'hold_categories' => [],
                'max_retain_until' => null,
            ];
            $targetTypes[] = $type;
            $targetIds[] = $id;
        }

        $rows = $this->inTenantTx($accountId, $companyId, static function (Connection $tx) use ($targetTypes, $targetIds, $accountId, $companyId): array {
            $hasDocHolds = (bool) ($tx->selectOne("SELECT pg_catalog.to_regclass('files.doc_legal_holds') IS NOT NULL AS ok")?->ok ?? false);
            $docHoldsUnion = $hasDocHolds ? <<<'SQL'

                    UNION ALL
                    SELECT
                        rt.target_type,
                        rt.target_id,
                        dh.id AS hold_id,
                        dh.basis_code AS hold_category,
                        dh.hold_until AS retain_until
                    FROM resolved_targets rt
                    JOIN files.doc_legal_holds dh
                      ON dh.company_id = ?::uuid
                     AND dh.released_at IS NULL
                     AND (dh.hold_until IS NULL OR dh.hold_until > pg_catalog.now())
                     AND (
                         (dh.target_type = 'node' AND (
                             dh.target_id = COALESCE(rt.linked_node_id, rt.target_id)
                             OR EXISTS (
                                 SELECT 1 FROM files.v_node_ancestors a
                                 WHERE a.tenant_id = dh.company_id
                                   AND a.ancestor_id = dh.target_id
                                   AND a.descendant_id = COALESCE(rt.linked_node_id, rt.target_id)
                             )
                         ))
                         OR (dh.target_type = 'drive' AND (
                             dh.drive_id = rt.target_id
                             OR EXISTS (
                                 SELECT 1 FROM files.v_nodes n
                                 WHERE n.tenant_id = dh.company_id
                                   AND n.drive_id = dh.drive_id
                                   AND n.id = COALESCE(rt.linked_node_id, rt.target_id)
                             )
                         ))
                     )
                SQL : '';

            $bindings = [
                '{'.implode(',', $targetTypes).'}',
                '{'.implode(',', $targetIds).'}',
                $accountId,
                $companyId,
                $accountId,
                $companyId,
            ];
            if ($hasDocHolds) {
                $bindings[] = $companyId;
            }

            return $tx->select(
                <<<SQL
                WITH targets AS (
                    SELECT t.target_type, t.target_id
                    FROM unnest(CAST(? AS text[]), CAST(? AS uuid[])) AS t(target_type, target_id)
                ),
                resolved_targets AS (
                    SELECT
                        t.target_type,
                        t.target_id,
                        CASE
                            WHEN t.target_type = 'node' THEN t.target_id
                            WHEN t.target_type = 'blob_pointer' THEN (
                                SELECT COALESCE(bp.node_id, CASE WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id ELSE NULL END)
                                FROM files.blob_pointers bp
                                WHERE bp.account_id = ?::uuid
                                  AND bp.company_id = ?::uuid
                                  AND bp.id = t.target_id
                                LIMIT 1
                            )
                            ELSE NULL
                        END AS linked_node_id
                    FROM targets t
                ),
                matched_holds AS (
                    SELECT
                        rt.target_type,
                        rt.target_id,
                        h.id AS hold_id,
                        h.hold_category,
                        h.retain_until
                    FROM resolved_targets rt
                    JOIN files.legal_holds h
                      ON h.account_id = ?::uuid
                     AND h.company_id = ?::uuid
                     AND h.status = 'active'
                     AND (
                         (h.scope_type = rt.target_type AND h.scope_id = rt.target_id)
                         OR (h.scope_type = 'node' AND (h.scope_id = rt.target_id OR (rt.linked_node_id IS NOT NULL AND h.scope_id = rt.linked_node_id)))
                         OR (
                             h.scope_type = 'folder_subtree'
                             AND (rt.target_type IN ('node', 'folder_subtree') OR rt.linked_node_id IS NOT NULL)
                             AND EXISTS (
                                 SELECT 1 FROM files.v_node_ancestors a
                                 WHERE a.tenant_id = h.company_id
                                   AND a.ancestor_id = h.scope_id
                                   AND a.descendant_id = COALESCE(rt.linked_node_id, rt.target_id)
                             )
                         )
                         OR (
                             h.scope_type = 'entity_drive'
                             AND (
                                 h.scope_id = rt.target_id
                                 OR EXISTS (
                                     SELECT 1 FROM files.v_nodes n
                                     WHERE n.tenant_id = h.company_id
                                       AND n.drive_id = h.scope_id
                                       AND n.id = COALESCE(rt.linked_node_id, rt.target_id)
                                 )
                                 OR EXISTS (
                                     SELECT 1 FROM files.blob_pointers bp
                                     WHERE bp.account_id = h.account_id
                                       AND bp.company_id = h.company_id
                                       AND bp.id = rt.target_id
                                       AND bp.owner_entity_id = h.scope_id
                                 )
                             )
                         )
                     ){$docHoldsUnion}
                )
                SELECT
                    target_type,
                    target_id::text AS target_id,
                    array_agg(DISTINCT hold_id::text) AS hold_ids,
                    array_agg(DISTINCT hold_category) AS hold_categories,
                    MAX(retain_until)::text AS max_retain_until
                FROM matched_holds
                GROUP BY target_type, target_id
                SQL,
                $bindings,
                false,
            );
        });

        foreach ($rows as $row) {
            $key = $row->target_type.':'.strtolower((string) $row->target_id);
            $holdIds = self::parsePgTextArray((string) ($row->hold_ids ?? '{}'));
            $categories = self::parsePgTextArray((string) ($row->hold_categories ?? '{}'));
            $results[$key] = [
                'held' => $holdIds !== [],
                'hold_ids' => $holdIds,
                'hold_categories' => $categories,
                'max_retain_until' => $row->max_retain_until !== null ? (string) $row->max_retain_until : null,
            ];
        }

        return $results;
    }

    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array
    {
        $row = $this->inTenantTx($accountId, $companyId, static fn (Connection $tx): mixed => $tx->selectOne(
            <<<'SQL'
            SELECT id, account_id, company_id, scope_type, scope_id,
                   hold_category, legal_basis_code, reason, external_ref,
                   status, placed_by_user_id, placed_at, retain_until,
                   released_by_user_id, dual_control_approver_id, release_reason, released_at
            FROM files.legal_holds
            WHERE account_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid
            SQL,
            [$accountId, $companyId, $holdId],
            false,
        ));

        return $row !== null ? (array) $row : null;
    }

    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $resolvedDigest = $jcsDigest ?? 'jcs-sha256-v1:'.hash('sha256', json_encode([
            'account_id' => strtolower($accountId),
            'hold_id' => strtolower($holdId),
            'dual_control_approver_id' => strtolower($dualControlApproverId),
            'release_reason' => $releaseReason,
        ], JSON_THROW_ON_ERROR));

        try {
            return $this->inTenantTx($accountId, $companyId, function (Connection $tx) use (
                $accountId,
                $companyId,
                $holdId,
                $releasedByUserId,
                $dualControlApproverId,
                $releaseReason,
                $idempotencyKey,
                $resolvedDigest,
                $referenceNow,
                $activeRoleId,
                $traceparent,
                $confirmationToken,
            ): array {
                if ($idempotencyKey !== null) {
                    $replay = $this->checkIdempotencyInTx(
                        $tx,
                        $accountId,
                        'files.legal_hold.release',
                        $idempotencyKey,
                        $resolvedDigest,
                        $referenceNow,
                    );
                    if ($replay !== null) {
                        return $replay;
                    }
                }

                if ($confirmationToken !== null
                    && ! $this->consumeConfirmationInTx(
                        $tx,
                        $accountId,
                        $releasedByUserId,
                        'files.legal_hold.release',
                        $resolvedDigest,
                        $confirmationToken,
                        $referenceNow,
                    )) {
                    throw DocumentVaultProblems::fromCode(
                        'confirmation_required',
                        428,
                        detail: 'Valid unconsumed HITL confirmation ticket bound to actor and payload is required.',
                    );
                }

                $existing = $tx->selectOne(
                    <<<'SQL'
                    SELECT id, placed_by_user_id, status
                    FROM files.legal_holds
                    WHERE account_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid
                    FOR UPDATE
                    SQL,
                    [$accountId, $companyId, $holdId],
                    false,
                );

                if ($existing === null) {
                    throw DocumentVaultProblems::fromCode('legal_hold_not_found', 404, detail: 'Legal hold not found.');
                }

                if ((string) $existing->status !== 'active') {
                    throw DocumentVaultProblems::fromCode('legal_hold_not_active', 409, detail: 'Legal hold is already released or expired.');
                }

                if (strcasecmp((string) $existing->placed_by_user_id, $releasedByUserId) === 0
                    || strcasecmp($dualControlApproverId, $releasedByUserId) === 0) {
                    throw DocumentVaultProblems::fromCode(
                        'sod_violation',
                        403,
                        detail: '4-eyes SoD violation: releaser must differ from placer and dual-control approver.',
                    );
                }

                $updated = $tx->selectOne(
                    <<<'SQL'
                    UPDATE files.legal_holds
                    SET status = 'released',
                        released_by_user_id = ?::uuid,
                        dual_control_approver_id = ?::uuid,
                        release_reason = ?,
                        released_at = clock_timestamp()
                    WHERE account_id = ?::uuid
                      AND company_id = ?::uuid
                      AND id = ?::uuid
                      AND status = 'active'
                    RETURNING id, account_id, company_id, scope_type, scope_id,
                              hold_category, legal_basis_code, status,
                              placed_by_user_id, released_by_user_id, dual_control_approver_id,
                              release_reason, released_at
                    SQL,
                    [$releasedByUserId, $dualControlApproverId, $releaseReason, $accountId, $companyId, $holdId],
                    false,
                );

                $result = (array) $updated;

                $this->publishOutboxEvent(
                    tx: $tx,
                    eventType: 'files.legal_hold.released.v1',
                    accountId: $accountId,
                    companyId: $companyId,
                    holdId: $holdId,
                    actorUserId: $releasedByUserId,
                    activeRoleId: $activeRoleId,
                    traceparent: $traceparent,
                    orderingSeq: 2,
                    revision: 2,
                    occurredAt: $referenceNow,
                    payload: [
                        'legal_hold_id' => $holdId,
                        'account_id' => $accountId,
                        'company_id' => $companyId,
                        'scope_type' => (string) $result['scope_type'],
                        'scope_id' => (string) $result['scope_id'],
                        'released_by_user_id' => $releasedByUserId,
                        'dual_control_approver_id' => $dualControlApproverId,
                        'released_at' => (string) $result['released_at'],
                    ],
                    consumers: ['files.legal_hold_released_reeval', 'events_audit', 'crm'],
                );

                if ($idempotencyKey !== null) {
                    $this->storeIdempotencyInTx(
                        $tx,
                        $accountId,
                        'files.legal_hold.release',
                        $idempotencyKey,
                        $resolvedDigest,
                        $result,
                        $referenceNow->modify('+24 hours'),
                    );
                }

                return $result;
            }, $releasedByUserId);
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '23514') {
                throw DocumentVaultProblems::fromCode('sod_violation', 403, detail: 'Database SoD constraint rejected legal hold release.');
            }
            throw $failure;
        }
    }

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    private function inTenantTx(string $accountId, string $companyId, callable $work, ?string $actorId = null): mixed
    {
        $db = $this->database->connection('pgsql');

        $runner = static function (Connection $tx) use ($accountId, $companyId, $actorId, $work): mixed {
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

            return $work($tx);
        };

        return $db->transaction($runner);
    }

    private function consumeConfirmationInTx(
        Connection $tx,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        if (preg_match('/\Aat1:[A-Za-z0-9_.-]{8,256}\z/', $confirmationToken) !== 1) {
            return false;
        }

        $ticketHash = hash('sha256', $confirmationToken);
        $row = $tx->selectOne(
            <<<'SQL'
            UPDATE files.hitl_confirmation_tickets
            SET consumed_at = pg_catalog.clock_timestamp()
            WHERE account_id = ?::uuid
              AND ticket_hash = ?
              AND actor_user_id = ?::uuid
              AND operation_id = ?
              AND payload_digest = ?
              AND expires_at > GREATEST(pg_catalog.now(), ?::timestamptz)
              AND consumed_at IS NULL
            RETURNING id
            SQL,
            [
                $accountId,
                $ticketHash,
                $actorUserId,
                $operationId,
                $payloadDigest,
                $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            ],
            false,
        );

        return $row !== null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function checkIdempotencyInTx(
        Connection $tx,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        string $jcsDigest,
        DateTimeImmutable $now,
    ): ?array {
        $existing = $tx->selectOne(
            <<<'SQL'
            SELECT request_jcs_digest, response_payload, expires_at
            FROM files.compliance_idempotency_keys
            WHERE account_id = ?::uuid
              AND operation_id = ?
              AND idempotency_key = ?
            FOR UPDATE
            SQL,
            [$accountId, $operationId, $idempotencyKey],
            false,
        );

        if ($existing === null) {
            return null;
        }

        $expiresAt = new DateTimeImmutable((string) $existing->expires_at);
        if ($expiresAt <= $now) {
            $tx->delete(
                <<<'SQL'
                DELETE FROM files.compliance_idempotency_keys
                WHERE account_id = ?::uuid AND operation_id = ? AND idempotency_key = ?
                SQL,
                [$accountId, $operationId, $idempotencyKey],
            );

            return null;
        }

        if (! hash_equals((string) $existing->request_jcs_digest, $jcsDigest)) {
            throw DocumentVaultProblems::fromCode(
                'idempotency_payload_mismatch',
                409,
                detail: 'Idempotency key was already used with a divergent RFC 8785 JCS payload.',
            );
        }

        $decoded = json_decode((string) $existing->response_payload, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $responsePayload
     */
    private function storeIdempotencyInTx(
        Connection $tx,
        string $accountId,
        string $operationId,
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
                ?::uuid, ?::uuid, ?, ?, ?, ?::jsonb, ?::timestamptz
            )
            ON CONFLICT (account_id, operation_id, idempotency_key) DO UPDATE
            SET request_jcs_digest = EXCLUDED.request_jcs_digest,
                response_payload = EXCLUDED.response_payload,
                expires_at = EXCLUDED.expires_at
            SQL,
            [
                (string) Str::uuid7(),
                $accountId,
                $operationId,
                $idempotencyKey,
                $jcsDigest,
                json_encode($responsePayload, JSON_THROW_ON_ERROR),
                $expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            ],
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $consumers
     */
    private function publishOutboxEvent(
        Connection $tx,
        string $eventType,
        string $accountId,
        string $companyId,
        string $holdId,
        string $actorUserId,
        ?string $activeRoleId,
        ?string $traceparent,
        int $orderingSeq,
        int $revision,
        DateTimeImmutable $occurredAt,
        array $payload,
        array $consumers,
    ): void {
        $hasHumanIdentity = $activeRoleId !== null && $traceparent !== null;
        $envelope = $this->outbox->buildEnvelope(
            eventId: (string) Str::uuid7(),
            eventType: $eventType,
            producerCell: 'files',
            routingScope: 'intra_account',
            accountId: $accountId,
            scopeId: $companyId,
            originScopeType: 'entity',
            originScopeId: $holdId,
            actorType: $hasHumanIdentity ? 'human' : 'system',
            actorId: $hasHumanIdentity ? $actorUserId : null,
            activeRoleId: $hasHumanIdentity ? $activeRoleId : null,
            orderingKey: 'files:legal_hold:'.$holdId,
            orderingSeq: $orderingSeq,
            revision: $revision,
            traceparent: $traceparent,
            payload: $payload,
            occurredAt: $occurredAt,
        );

        if ($this->outbox->write($tx, $envelope, $consumers)->eventId !== $envelope->eventId) {
            throw new LogicException(sprintf('Outbox receipt mismatch for legal hold event "%s".', $eventType));
        }
    }

    /**
     * @return list<string>
     */
    private static function parsePgTextArray(string $pgArray): array
    {
        $trimmed = trim($pgArray, '{}');
        if ($trimmed === '') {
            return [];
        }

        return array_values(array_map(
            static fn (string $v): string => trim($v, '"'),
            explode(',', $trimmed),
        ));
    }
}
