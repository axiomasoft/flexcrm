<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Vaulter\Drive\Repositories\TenantDriveQueries;

/**
 * Correlated with target t. Batch lookup allows direct entity/drive references.
 * At purge time every physical pointer must independently pass both hold checks.
 */
final readonly class HoldCoverage
{
    public function __construct(private Connection $db, private TenantDriveQueries $vault) {}

    public function statutory(bool $purging): Builder
    {
        $holds = $this->db->table('files.legal_holds as h')
            ->select(['h.id', 'h.hold_category', 'h.retain_until'])
            ->whereColumn('h.account_id', 't.account_id')
            ->whereColumn('h.company_id', 't.company_id')
            ->where('h.status', 'active');

        return $holds->where(function (Builder $match) use ($purging): void {
            if ($purging) {
                $match->whereColumn('h.scope_id', 't.target_id')->orWhereColumn('h.scope_id', 't.pointer_id');
            } else {
                $match->whereColumn('h.scope_id', 't.target_id')
                    ->where(fn (Builder $q) => $q->whereColumn('h.scope_type', 't.target_type')->orWhere('h.scope_type', 'node'));
            }
            $match->orWhere(fn (Builder $q) => $q->where('h.scope_type', 'node')->whereColumn('h.scope_id', 't.node_id'))
                ->orWhere(fn (Builder $q) => $q->where('h.scope_type', 'folder_subtree')
                    ->whereExists($this->ancestors('h.scope_id', 't.node_id')))
                ->orWhere(fn (Builder $q) => $q->where('h.scope_type', 'entity_drive')
                    ->where(function (Builder $drive) use ($purging): void {
                        $drive->whereColumn('h.scope_id', 't.owner_id')->orWhereExists($this->drive('h.scope_id'));
                        if (! $purging) {
                            $drive->orWhereColumn('h.scope_id', 't.target_id');
                        }
                    }));
        });
    }

    public function documents(bool $purging): Builder
    {
        return $this->db->table('files.doc_legal_holds as h')
            ->select(['h.id', 'h.basis_code as hold_category', 'h.hold_until as retain_until'])
            ->whereColumn('h.company_id', 't.company_id')
            ->whereNull('h.released_at')
            ->where(fn (Builder $q) => $q->whereNull('h.hold_until')->orWhereRaw('h.hold_until > pg_catalog.now()'))
            ->where(function (Builder $match) use ($purging): void {
                $match->where('h.target_type', 'node')
                    ->where(fn (Builder $node) => $node->whereColumn('h.target_id', 't.lookup_id')
                        ->orWhereExists($this->ancestors('h.target_id', 't.lookup_id')))
                    // A pointer identifies a node, not an individual revision. Retain the node
                    // while any of its revisions is held, including on the final purge check.
                    ->orWhere(fn (Builder $q) => $q->where('h.target_type', 'file_revision')
                        ->whereExists($this->vault->revisions()->whereColumn('r.id', 'h.target_id')
                            ->whereColumn('n.drive_id', 'h.drive_id')->whereColumn('n.id', 't.node_id')))
                    ->orWhere(fn (Builder $q) => $q->where('h.target_type', 'drive')
                        ->where(function (Builder $drive) use ($purging): void {
                            $drive->whereExists($this->drive('h.drive_id'));
                            if (! $purging) {
                                $drive->orWhereColumn('h.drive_id', 't.target_id');
                            }
                        }));
            });
    }

    private function ancestors(string $ancestor, string $descendant): Builder
    {
        return $this->db->table('files.v_node_ancestors as a')->select('a.ancestor_id')
            ->whereColumn('a.tenant_id', 't.company_id')
            ->whereColumn('a.ancestor_id', $ancestor)->whereColumn('a.descendant_id', $descendant);
    }

    private function drive(string $drive): Builder
    {
        return $this->db->table('files.v_nodes as n')->select('n.id')
            ->whereColumn('n.tenant_id', 't.company_id')
            ->whereColumn('n.drive_id', $drive)->whereColumn('n.id', 't.lookup_id');
    }
}
