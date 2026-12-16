<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class PurgeCandidates
{
    public function __construct(private Connection $db, private TenantDriveQueries $vault) {}

    /** Lock whole items first. The limit counts items, never individual object versions. */
    public function lock(string $account, string $oldestLsn, string $now, int $limit): array
    {
        $items = $this->db->table('files.erasure_job_items as i')
            ->join('files.erasure_jobs as j', fn (JoinClause $join) => $join
                ->on('j.id', 'i.erasure_job_id')->on('j.account_id', 'i.account_id'))
            ->joinLateral($this->verifiedPointers(), 'versions')
            ->select(['i.id', 'i.account_id', 'i.erasure_job_id', 'i.target_type', 'i.target_id', 'i.dek_shred_lsn',
                'j.orchestrator_run_id', 'j.subject_person_id', 'j.legal_basis', 'j.pitr_safe_after', 'versions.pointer_ids'])
            ->where('i.account_id', $account)
            ->where(fn (Builder $q) => $q->where('i.state', 'dek_shredded')
                ->orWhere(fn (Builder $lease) => $lease->where('i.state', 's3_purging')->whereRaw('i.claimed_until < pg_catalog.now()')))
            ->whereRaw('?::pg_lsn > i.dek_shred_lsn', [$oldestLsn])
            ->whereRaw('least(pg_catalog.now(), ?::timestamptz) > j.pitr_safe_after', [$now])
            ->orderBy('i.id')->limit($limit)->lock('for update of i skip locked');

        $node = self::NODE;
        return $this->db->select(<<<SQL
            WITH claimed AS MATERIALIZED ({$items->toSql()})
            SELECT i.id AS item_id, i.account_id, i.erasure_job_id, i.target_type, i.target_id,
                   i.dek_shred_lsn::text, i.orchestrator_run_id, i.subject_person_id, i.legal_basis,
                   i.pitr_safe_after, bp.id AS blob_pointer_id, bp.blob_id, bp.company_id, $node AS node_id,
                   bp.s3_disk, bp.s3_object_key, bp.s3_version_id, bp.custody_receipt_version_id, bp.custody_verified_at
            FROM claimed i CROSS JOIN LATERAL pg_catalog.unnest(i.pointer_ids) AS pointer(id)
            JOIN files.blob_pointers bp ON bp.id = pointer.id AND bp.account_id = i.account_id
            ORDER BY i.id, bp.id
            SQL, $items->getBindings(), false);
    }

    private const NODE = <<<'SQL'
        coalesce(bp.node_id, CASE WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id
                                   WHEN i.target_type = 'node' THEN i.target_id END)
        SQL;

    private function pointers(): Builder
    {
        return $this->db->table('files.blob_pointers as bp')
            ->select(['bp.account_id', 'bp.company_id', 'i.target_id', 'bp.id as pointer_id',
                'bp.owner_entity_id as owner_id', 'bp.custody_verified_at', 'bp.custody_receipt_version_id',
                'bp.s3_version_id', 'bp.s3_disk', 'bp.s3_object_key'])
            ->selectRaw(self::NODE.' AS node_id, '.self::NODE.' AS lookup_id')
            ->whereColumn('bp.account_id', 'i.account_id')
            ->whereRaw(<<<'SQL'
                ((i.target_type = 'blob_pointer' AND bp.id = i.target_id)
                OR (i.target_type = 'node' AND (bp.node_id = i.target_id
                    OR (bp.owner_entity_type = 'files.node' AND bp.owner_entity_id = i.target_id))))
                SQL);
    }

    private function verifiedPointers(): Builder
    {
        $coverage = new HoldCoverage($this->db, $this->vault);
        $documents = $coverage->documents(purging: true);
        $statutory = $coverage->statutory(purging: true);

        // Filtering unsafe rows in WHERE would let a partially verified item through.
        return $this->db->query()->fromSub($this->pointers(), 't')
            ->selectRaw('array_agg(t.pointer_id) as pointer_ids')
            ->havingRaw(<<<SQL
                bool_and(t.custody_verified_at IS NOT NULL
                    AND t.custody_receipt_version_id IS NOT NULL AND t.custody_receipt_version_id <> ''
                    AND t.s3_version_id IS NOT NULL AND t.custody_receipt_version_id = t.s3_version_id
                    AND t.s3_disk IS NOT NULL AND t.s3_disk = 'vaulter_s3'
                    AND t.s3_object_key IS NOT NULL AND t.s3_object_key <> ''
                    AND NOT EXISTS ({$documents->toSql()})
                    AND NOT EXISTS ({$statutory->toSql()}))
                SQL, [...$documents->getBindings(), ...$statutory->getBindings()]);
    }
}
