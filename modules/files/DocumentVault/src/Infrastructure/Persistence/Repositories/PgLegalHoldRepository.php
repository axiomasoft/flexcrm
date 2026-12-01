<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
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
}
