<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Repositories\TenantDriveQueries;

final readonly class HeldTargets
{
    public function __construct(private Connection $db, private DatabaseOptions $tables) {}

    /** @param list<array{target_type: string, target_id: string}> $targets */
    public function evaluate(string $account, string $company, array $targets): array
    {
        $results = [];
        foreach ($targets as $target) {
            $results[$target['target_type'].':'.strtolower($target['target_id'])] = [
                'held' => false, 'hold_ids' => [], 'hold_categories' => [], 'max_retain_until' => null,
            ];
        }

        $coverage = new HoldCoverage($this->db, new TenantDriveQueries($this->db, $company, $this->tables, 'files'));
        $matches = $coverage->statutory(purging: false);
        if ($this->db->selectOne("SELECT pg_catalog.to_regclass('files.doc_legal_holds') IS NOT NULL AS ok", [], false)->ok) {
            $matches->unionAll($coverage->documents(purging: false));
        }

        $rows = $this->db->query()->useWritePdo()
            ->fromSub($this->resolve($account, $company, $targets), 't')
            ->joinLateral($matches, 'm')
            ->select(['t.target_type', 't.target_id'])
            ->selectRaw('jsonb_agg(DISTINCT m.id) AS hold_ids, jsonb_agg(DISTINCT m.hold_category) AS categories')
            ->selectRaw('max(m.retain_until) AS max_retain_until')
            ->groupBy('t.target_type', 't.target_id')->get();

        foreach ($rows as $row) {
            $results[$row->target_type.':'.$row->target_id] = [
                'held' => true,
                'hold_ids' => json_decode($row->hold_ids, true, flags: JSON_THROW_ON_ERROR),
                'hold_categories' => json_decode($row->categories, true, flags: JSON_THROW_ON_ERROR),
                'max_retain_until' => $row->max_retain_until,
            ];
        }

        return $results;
    }

    private function resolve(string $account, string $company, array $targets): Builder
    {
        $links = $this->db->query()
            ->fromRaw('jsonb_to_recordset(?::jsonb) as x(target_type text, target_id uuid)', [
                json_encode(array_values($targets), JSON_THROW_ON_ERROR),
            ])
            ->leftJoin('files.blob_pointers as bp', fn (JoinClause $join) => $join
                ->on('bp.id', 'x.target_id')->where('bp.account_id', $account)->where('bp.company_id', $company))
            ->select(['x.target_type', 'x.target_id', 'bp.owner_entity_id as owner_id'])
            ->selectRaw('?::uuid as account_id, ?::uuid as company_id', [$account, $company])
            ->selectRaw(<<<'SQL'
                CASE WHEN x.target_type IN ('node', 'folder_subtree') THEN x.target_id
                     WHEN x.target_type = 'blob_pointer' THEN coalesce(bp.node_id,
                         CASE WHEN bp.owner_entity_type = 'files.node' THEN bp.owner_entity_id END)
                END AS node_id
                SQL);

        return $this->db->query()->fromSub($links, 'links')
            ->selectRaw('links.*, coalesce(links.node_id, links.target_id) as lookup_id');
    }
}
