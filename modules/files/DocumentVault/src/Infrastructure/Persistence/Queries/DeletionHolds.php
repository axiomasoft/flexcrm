<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class DeletionHolds
{
    public function __construct(private Connection $db, private DatabaseOptions $tables) {}

    /** @param list<string> $nodes An empty list means the entire drive. */
    public function blocks(string $company, string $drive, array $nodes): bool
    {
        $holds = $this->db->table('files.doc_legal_holds as h')->useWritePdo()
            ->where('h.company_id', $company)->where('h.drive_id', $drive)->whereNull('h.released_at');
        if ($nodes === []) {
            return $holds->exists();
        }

        // A held ancestor protects its contents. A held descendant prevents removal of its parent.
        $ids = '{'.implode(',', $nodes).'}';
        $related = $this->ancestors()->where(static fn (Builder $match) => $match
            ->where(static fn (Builder $q) => $q->whereColumn('a.ancestor_id', 'h.target_id')
                ->whereRaw('a.descendant_id = ANY(?::uuid[])', [$ids]))
            ->orWhere(static fn (Builder $q) => $q->whereColumn('a.descendant_id', 'h.target_id')
                ->whereRaw('a.ancestor_id = ANY(?::uuid[])', [$ids])));

        // Vaulter supplies the node even for revision removal. Check all of its revisions.
        $vault = new TenantDriveQueries($this->db, $company, $this->tables, 'files');
        $revisions = $vault->revisions()->whereColumn('r.id', 'h.target_id')
            ->whereColumn('n.drive_id', 'h.drive_id')
            ->whereExists($this->ancestors()->whereColumn('a.descendant_id', 'n.id')
                ->whereRaw('a.ancestor_id = ANY(?::uuid[])', [$ids]));

        return $holds->where(static fn (Builder $q) => $q->where('h.target_type', 'drive')
            ->orWhere(static fn (Builder $node) => $node->where('h.target_type', 'node')->whereExists($related))
            ->orWhere(static fn (Builder $rev) => $rev->where('h.target_type', 'file_revision')->whereExists($revisions))
        )->exists();
    }

    /**
     * Vaulter holds the tree lock and the exact affected nodes. Closure includes each
     * node itself at depth zero. A drive purge must also see pins already in trash.
     *
     * @param list<string> $nodes
     */
    public function protectedRevision(string $company, string $drive, array $nodes): bool
    {
        foreach (['file', 'document'] as $kind) {
            $pins = $this->db->table('files.v_nodes as n')->useWritePdo()
                ->where('n.tenant_id', $company)->where('n.drive_id', $drive)
                ->join('files.v_'.$kind.'s as o', 'o.node_id', '=', 'n.id')
                ->whereColumn('o.tenant_id', 'n.tenant_id')
                ->join('files.v_'.$kind.'_revisions as r', 'r.'.$kind.'_id', '=', 'o.id')
                ->whereColumn('r.tenant_id', 'n.tenant_id')->where('r.keep_forever', true);
            if ($nodes !== []) {
                $pins->whereExists($this->db->table('files.v_node_ancestors as a')->selectRaw('1')
                    ->whereColumn('a.tenant_id', 'n.tenant_id')->whereColumn('a.drive_id', 'n.drive_id')
                    ->whereColumn('a.descendant_id', 'n.id')->whereIn('a.ancestor_id', $nodes));
            }
            if ($pins->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Called under the same per-target transaction lock used by key erasure. */
    public function alreadyErased(string $account, string $target): bool
    {
        $jobs = $this->db->table('files.erasure_job_items')->select('id')
            ->where('account_id', $account)->where('target_id', $target)
            ->whereIn('state', ['dek_shredded', 's3_purging', 's3_purged']);
        $pointers = $this->db->table('files.blob_pointers')->select('id')
            ->where('account_id', $account)->whereNotNull('dek_shred_lsn')
            ->where(static fn (Builder $q) => $q->where('id', $target)->orWhere('node_id', $target)
                ->orWhere(static fn (Builder $owner) => $owner
                    ->where('owner_entity_type', 'files.node')->where('owner_entity_id', $target)));

        return $jobs->useWritePdo()->unionAll($pointers)->exists();
    }

    private function ancestors(): Builder
    {
        return $this->db->table('files.v_node_ancestors as a')->select('a.ancestor_id')
            ->whereColumn('a.tenant_id', 'h.company_id')->whereColumn('a.drive_id', 'h.drive_id');
    }
}
