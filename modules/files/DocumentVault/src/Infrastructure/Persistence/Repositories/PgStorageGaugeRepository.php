<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGauge;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgStorageGaugeRepository implements StorageGaugeRepository
{
    public function __construct(private DatabaseManager $database, private OfficeFilesTransactionContext $transaction) {}

    public function sample(ScopeContext $scope): StorageGauge
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope,
            fn (Connection $db): StorageGauge => $this->sampleInTransaction($db, $scope->scopeId));
    }

    public function sampleInTransaction(Connection $db, string $company): StorageGauge
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Storage measurement requires a tenant transaction.');
        }

        $sample = $db->selectOne(<<<'SQL'
            WITH in_company AS (SELECT CAST(? AS uuid) AS id),
            held_revisions AS (
                SELECT DISTINCT r.id, r.blob_id, r.manifest_blob_id
                FROM files.v_file_revisions r
                JOIN files.v_files f ON (f.tenant_id, f.id) = (r.tenant_id, r.file_id)
                JOIN files.v_nodes n ON (n.tenant_id, n.id) = (f.tenant_id, f.node_id)
                JOIN files.doc_legal_holds h ON (h.company_id, h.drive_id) = (n.tenant_id, n.drive_id)
                WHERE r.tenant_id = (SELECT id FROM in_company) AND h.released_at IS NULL
                  AND (h.target_type = 'drive'
                    OR (h.target_type = 'file_revision' AND h.target_id = r.id)
                    OR (h.target_type = 'node' AND EXISTS (
                        SELECT 1 FROM files.v_node_ancestors a
                        WHERE (a.tenant_id, a.drive_id, a.ancestor_id, a.descendant_id)
                            = (n.tenant_id, n.drive_id, h.target_id, n.id)
                    )))
            ), held_blobs AS (
                SELECT blob_id FROM held_revisions
                UNION SELECT manifest_blob_id FROM held_revisions
                UNION SELECT e.blob_id FROM files.v_file_revision_blobs e JOIN held_revisions r ON r.id = e.file_revision_id
                    WHERE e.tenant_id = (SELECT id FROM in_company)
            )
            SELECT coalesce(sum(b.size_bytes) FILTER (WHERE h.blob_id IS NULL), 0)::text AS active_bytes,
                   coalesce(sum(b.size_bytes) FILTER (WHERE h.blob_id IS NOT NULL), 0)::text AS legal_hold_bytes
            FROM files.v_blobs b LEFT JOIN held_blobs h ON h.blob_id = b.id
            WHERE b.tenant_id = (SELECT id FROM in_company) AND b.dedup_scope = 'tenant'
              AND b.status IN ('pending', 'committed')
            SQL, [$company], false);

        return new StorageGauge(BigInteger::of($sample->active_bytes), BigInteger::of($sample->legal_hold_bytes));
    }

    public function assertUploadFits(Connection $db, string $company, int $bytes, ?string $limitGiB): void
    {
        $db->statement("SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))", ['flexcrm:storage:'.$company]);
        $reservations = $db->selectOne(<<<'SQL'
            SELECT coalesce(sum(total_size_bytes), 0)::text AS bytes
            FROM files.v_upload_sessions
            WHERE tenant_id = ? AND status IN ('initiated', 'uploading', 'assembled') AND expires_at > statement_timestamp()
            SQL, [$company], false);
        $this->sampleInTransaction($db, $company)->assertFits($bytes, $limitGiB, $reservations->bytes);
    }
}
