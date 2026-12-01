<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Projection\Repositories;

use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\SmartProcessQueryRepository;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewQuery;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgSmartProcessQueryRepository implements SmartProcessQueryRepository
{
    public function page(ConnectionInterface $db, string $company, string $entity, SavedViewQuery $query, ?array $trigram): array
    {
        $bindings = [$company, $entity];
        $search = '';
        if ($trigram !== null) {
            [$field, $term] = $trigram;
            $search = <<<'SQL'
                AND EXISTS (SELECT 1 FROM tasks.proc_idx_text i WHERE i.company_id = r.company_id
                    AND i.owner_kind = 'sp_record' AND i.scope_id = r.entity_def_id AND i.owner_id = r.id
                    AND i.field_id = ? AND i.is_trgm_indexed AND i.val_norm LIKE '%' || lower(?) || '%' ESCAPE '!')
                SQL;
            $bindings[] = $field;
            $bindings[] = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
        }
        $select = str_replace('FROM tasks.proc_entity_records r', 'FROM scoped_process_records r', $query->sql, $count);
        if ($count !== 1) {
            throw new LogicException('SavedViews did not compile a Smart Process record query.');
        }
        $sql = <<<SQL
            WITH scoped_process_records AS NOT MATERIALIZED (
                SELECT r.* FROM tasks.proc_entity_records r WHERE r.company_id = ? AND r.entity_def_id = ? {$search}
            )
            SELECT r.*, page.* FROM (
                SELECT ordered.*, row_number() OVER () AS position FROM ({$select}) ordered
            ) page JOIN scoped_process_records r ON r.id = page.id ORDER BY page.position
            SQL;

        return $db->select($sql, [...$bindings, ...$query->bindings], false);
    }
}
