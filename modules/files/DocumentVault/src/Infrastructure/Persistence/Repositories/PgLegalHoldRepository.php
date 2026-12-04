<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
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
        private VaulterDatabase $vaulter,
        private OfficeFilesTransactionContext $transaction,
    ) {}

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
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
    ): array {
        $db = $this->database->connection('pgsql');

        return $db->transaction(static function (Connection $tx) use (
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
        ): array {
            $erased = $tx->selectOne(
                <<<'SQL'
                SELECT (
                    EXISTS (
                        SELECT 1 FROM files.erasure_job_items eji
                        WHERE eji.account_id = ?::uuid
                          AND eji.target_id = ?::uuid
                          AND eji.state IN ('dek_shredded', 's3_purged')
                    )
                    OR EXISTS (
                        SELECT 1 FROM files.blob_pointers bp
                        WHERE bp.account_id = ?::uuid
                          AND bp.id = ?::uuid
                          AND bp.dek_shred_lsn IS NOT NULL
                    )
                ) AS already_erased
                SQL,
                [$accountId, $scopeId, $accountId, $scopeId],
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

            return (array) $row;
        });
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

        $db = $this->database->connection('pgsql');
        $rows = $db->select(
            <<<'SQL'
            WITH targets AS (
                SELECT t.target_type, t.target_id
                FROM unnest(CAST(? AS text[]), CAST(? AS uuid[])) AS t(target_type, target_id)
            ),
            matched_holds AS (
                SELECT
                    t.target_type,
                    t.target_id,
                    h.id AS hold_id,
                    h.hold_category,
                    h.retain_until
                FROM targets t
                JOIN files.legal_holds h
                  ON h.account_id = ?::uuid
                 AND h.company_id = ?::uuid
                 AND h.status = 'active'
                 AND (
                     (h.scope_type = t.target_type AND h.scope_id = t.target_id)
                     OR (h.scope_type = 'node' AND h.scope_id = t.target_id)
                     OR (
                         h.scope_type = 'folder_subtree'
                         AND t.target_type IN ('node', 'folder_subtree')
                         AND EXISTS (
                             SELECT 1 FROM files.v_node_ancestors a
                             WHERE a.tenant_id = h.company_id
                               AND a.ancestor_id = h.scope_id
                               AND a.descendant_id = t.target_id
                         )
                     )
                     OR (
                         h.scope_type = 'entity_drive'
                         AND (
                             h.scope_id = t.target_id
                             OR EXISTS (
                                 SELECT 1 FROM files.v_nodes n
                                 WHERE n.tenant_id = h.company_id
                                   AND n.drive_id = h.scope_id
                                   AND n.id = t.target_id
                             )
                             OR EXISTS (
                                 SELECT 1 FROM files.blob_pointers bp
                                 WHERE bp.account_id = h.account_id
                                   AND bp.company_id = h.company_id
                                   AND bp.id = t.target_id
                                   AND bp.owner_entity_id = h.scope_id
                             )
                         )
                     )
                 )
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
            [
                '{'.implode(',', $targetTypes).'}',
                '{'.implode(',', $targetIds).'}',
                $accountId,
                $companyId,
            ],
            false,
        );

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
        $row = $this->database->connection('pgsql')->selectOne(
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
        );

        return $row !== null ? (array) $row : null;
    }

    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
    ): array {
        $db = $this->database->connection('pgsql');

        try {
            return $db->transaction(static function (Connection $tx) use (
                $accountId,
                $companyId,
                $holdId,
                $releasedByUserId,
                $dualControlApproverId,
                $releaseReason,
            ): array {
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

                return (array) $updated;
            });
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '23514') {
                throw DocumentVaultProblems::fromCode('sod_violation', 403, detail: 'Database SoD constraint rejected legal hold release.');
            }
            throw $failure;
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
