<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

final class PgWorkflowRepository implements WorkflowRepository
{
    public function find(ConnectionInterface $db, WorkflowRecord $record, string $company, array $where, bool $lock = false): ?stdClass
    {
        return $this->list($db, $record, $company, $where, 1, $lock)[0] ?? null;
    }

    public function list(ConnectionInterface $db, WorkflowRecord $record, string $company, array $where, int $limit = 100, bool $lock = false, ?string $after = null): array
    {
        $query = $this->query($db, $record, $company);
        foreach ($where as $column => $value) {
            is_array($value) ? $query->whereIn($column, $value) : $query->where($column, $value);
        }
        if ($after !== null) {
            $query->where('id', '>', $after);
        }
        if ($lock) {
            $query->lock(match ($record) {
                WorkflowRecord::Instance, WorkflowRecord::Approval, WorkflowRecord::Assignment => 'FOR UPDATE',
                default => 'FOR UPDATE NOWAIT',
            });
        }

        return $query->orderBy('id')->limit($limit)->get()->all();
    }

    public function insert(ConnectionInterface $db, WorkflowRecord $record, string $company, array $data): stdClass
    {
        $id = (string) Str::uuid7();
        $row = ['id' => $id, 'company_id' => $company] + $data;
        if (!$this->query($db, $record, $company)->insert($row)) {
            throw new LogicException('Workflow insert did not complete.');
        }

        return $this->find($db, $record, $company, ['id' => $id])
            ?? throw new LogicException('Inserted workflow record is not visible.');
    }

    public function update(ConnectionInterface $db, WorkflowRecord $record, string $company, string $id, array $changes): void
    {
        if ($this->query($db, $record, $company)->where('id', $id)->update($changes) !== 1) {
            throw new LogicException('Workflow update did not affect exactly one row.');
        }
    }

    public function delete(ConnectionInterface $db, WorkflowRecord $record, string $company, string $id): void
    {
        if ($this->query($db, $record, $company)->where('id', $id)->delete() !== 1) {
            throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
        }
    }

    public function subjectFieldTypes(ConnectionInterface $db, string $company, string $schemaId): array
    {
        if ($db->selectOne("SELECT pg_catalog.to_regclass('tasks.proc_field_defs') IS NOT NULL AND pg_catalog.to_regclass('tasks.proc_field_schemas') IS NOT NULL AS ready", [], false)?->ready !== true) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_FIELD_SCHEMA');
        }
        $schema = $db->table('tasks.proc_field_schemas')->useWritePdo()->where('company_id', $company)->where('id', $schemaId);
        if (!$schema->exists()) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_FIELD_SCHEMA');
        }
        $fields = $db->table('tasks.proc_field_defs')->useWritePdo()->where('company_id', $company)
            ->where('schema_id', $schemaId)->pluck('field_type', 'field_key');
        $types = [];
        foreach ($fields as $key => $type) {
            $mapped = match ($type) {
                'integer', 'decimal' => 'decimal',
                'money_minor' => 'money',
                'boolean' => 'bool',
                'string', 'text', 'date', 'timestamptz', 'enum', 'user_ref', 'dept_ref', 'entity_ref', 'file_ref' => 'string',
                default => null,
            };
            if ($mapped !== null) {
                $types['subject.fields.'.$key] = $mapped;
            }
        }

        return $types;
    }

    public function markTaskForReassignment(ConnectionInterface $db, string $company, string $taskId): void
    {
        $db->table('tasks.tsk_tasks')->where('company_id', $company)->where('id', $taskId)
            ->update(['needs_reassignment' => true]);
    }

    public function fence(ConnectionInterface $db, string $company, string $key): void
    {
        if ($db->selectOne('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 4701)) AS acquired',
            [$company.':'.$key], false)?->acquired !== true) {
            throw WorkflowsProblems::fromCode('command_in_progress', 409);
        }
    }

    private function query(ConnectionInterface $db, WorkflowRecord $record, string $company): Builder
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('A scoped workflow transaction is required.');
        }

        return $db->table('tasks.'.$record->value)->useWritePdo()->where('company_id', $company);
    }
}
