<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Brick\Math\BigInteger;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGauge;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use LogicException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class StorageUsage
{
    public function __construct(private DatabaseOptions $tables) {}

    public function sampleInTransaction(Connection $db, string $company): StorageGauge
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Storage measurement requires a tenant transaction.');
        }

        $vault = new TenantDriveQueries($db, $company, $this->tables, 'files');
        $held = $vault->revisions()->whereExists(self::holdsForRevision($db));
        $blobs = $vault->storedBlobs()->where('b.dedup_scope', 'tenant')->select(['b.id', 'b.size_bytes']);

        // Read one snapshot. UNION counts shared data, manifests and chunks only once.
        $sample = $db->selectOne(<<<SQL
            WITH held AS ({$held->toSql()}), retained AS (
                SELECT blob_id FROM held
                UNION SELECT manifest_blob_id FROM held
                UNION SELECT e.blob_id FROM files.v_file_revision_blobs e
                    JOIN held ON held.id = e.file_revision_id WHERE e.tenant_id = ?
            )
            SELECT coalesce(sum(b.size_bytes) FILTER (WHERE h.blob_id IS NULL), 0)::text AS active_bytes,
                   coalesce(sum(b.size_bytes) FILTER (WHERE h.blob_id IS NOT NULL), 0)::text AS legal_hold_bytes
            FROM ({$blobs->toSql()}) b LEFT JOIN retained h ON h.blob_id = b.id
            SQL, [...$held->getBindings(), $company, ...$blobs->getBindings()], false);

        return new StorageGauge(BigInteger::of($sample->active_bytes), BigInteger::of($sample->legal_hold_bytes));
    }

    private static function holdsForRevision(Connection $db): Builder
    {
        return $db->table('files.doc_legal_holds as h')->select('h.id')
            ->whereColumn('h.company_id', 'n.tenant_id')->whereColumn('h.drive_id', 'n.drive_id')
            ->whereNull('h.released_at')
            ->where(static fn (Builder $holds) => $holds->where('h.target_type', 'drive')
                ->orWhere(static fn (Builder $q) => $q->where('h.target_type', 'file_revision')->whereColumn('h.target_id', 'r.id'))
                ->orWhere(static fn (Builder $q) => $q->where('h.target_type', 'node')->whereExists(
                    $db->table('files.v_node_ancestors as a')->select('a.ancestor_id')
                        ->whereColumn('a.tenant_id', 'n.tenant_id')->whereColumn('a.drive_id', 'n.drive_id')
                        ->whereColumn('a.ancestor_id', 'h.target_id')->whereColumn('a.descendant_id', 'n.id')
                )));
    }

    public function reservedBytes(Connection $db, string $company): string
    {
        $vault = new TenantDriveQueries($db, $company, $this->tables, 'files');

        return (string) $vault->reservedUploads()->sum('u.total_size_bytes');
    }
}
