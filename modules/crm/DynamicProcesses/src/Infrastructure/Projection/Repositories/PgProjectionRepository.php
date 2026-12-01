<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Projection\Repositories;

use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final class PgProjectionRepository implements ProjectionRepository
{
    private const int CHUNK = 100;

    public function lockSchema(ConnectionInterface $db, string $schema, bool $exclusive = false): void
    {
        $db->selectOne('SELECT tasks.proc_lock_field_schema(?::uuid, ?::boolean)', [$schema, $exclusive], false);
    }

    public function fields(ConnectionInterface $db, string $company, string $schema): array
    {
        return $db->table('tasks.proc_field_defs')->where('company_id', $company)->where('schema_id', $schema)
            ->selectRaw('*, to_json(required_on_statuses) AS statuses_json')->orderBy('id')->get()->keyBy('field_key')->all();
    }

    public function field(ConnectionInterface $db, string $company, string $id): ?stdClass
    {
        return $db->table('tasks.proc_field_defs as f')->join('tasks.proc_field_schemas as s', static function ($join): void {
            $join->on('s.company_id', '=', 'f.company_id')->on('s.id', '=', 'f.schema_id');
        })->where('f.company_id', $company)->where('f.id', $id)->first(['f.*', 's.owner_kind']);
    }

    public function changeIndex(ConnectionInterface $db, string $company, string $id, array $changes): void
    {
        $db->table('tasks.proc_field_defs')->where('company_id', $company)->where('id', $id)->update($changes);
    }

    public function synchronizeRecord(ConnectionInterface $db, string $company, string $schema, stdClass $record): void
    {
        $db->select(<<<'SQL'
            SELECT tasks.proc_project_field('sp_record', ?::uuid, ?::uuid, f, ?::jsonb -> f.field_key)
            FROM tasks.proc_field_defs f
            WHERE company_id = ? AND schema_id = ? AND index_state IN ('ready','backfilling')
            ORDER BY f.id
            SQL, [$record->id, $record->entity_def_id, $record->data, $company, $schema], false);
    }

    public function clearRecord(ConnectionInterface $db, string $company, string $id): void
    {
        $db->selectOne("SELECT tasks.proc_clear_projections(?::uuid, 'sp_record', ?::uuid, NULL)", [$company, $id], false);
    }

    public function backfillChunk(ConnectionInterface $db, string $company, stdClass $field, ?string $after): ?string
    {
        [$owner, $table, $scope, $data, $definitions, $active] = match ($field->owner_kind) {
            'smart_process' => ['sp_record', 'proc_records', 'entity_def_id', 'data', 'proc_custom_entities', 'AND r.archived_at IS NULL'],
            'task_type' => ['task', 'tsk_tasks', 'task_type_id', 'custom_data', 'tsk_task_types', ''],
        };
        $rows = $db->select(<<<SQL
            WITH batch AS MATERIALIZED (
                SELECT r.id, r.{$scope} AS scope_id, r.{$data} AS data
                FROM tasks.{$table} r JOIN tasks.{$definitions} d ON d.company_id = r.company_id AND d.id = r.{$scope}
                WHERE r.company_id = ? AND d.field_schema_id = ? AND (?::uuid IS NULL OR r.id > ?::uuid) {$active}
                ORDER BY r.id LIMIT ?
            )
            SELECT b.id, tasks.proc_project_field(?, b.id, b.scope_id, f, b.data -> f.field_key)
            FROM batch b CROSS JOIN tasks.proc_field_defs f WHERE f.company_id = ? AND f.id = ?
            ORDER BY b.id
            SQL, [$company, $field->schema_id, $after, $after, self::CHUNK, $owner, $company, $field->id], false);

        return count($rows) === self::CHUNK ? $rows[self::CHUNK - 1]->id : null;
    }
}
