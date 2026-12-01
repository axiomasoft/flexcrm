<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime;

use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use stdClass;

interface WorkflowRepository
{
    public function find(ConnectionInterface $db, WorkflowRecord $record, string $company, array $where, bool $lock = false): ?stdClass;

    /** @return list<stdClass> */
    public function list(ConnectionInterface $db, WorkflowRecord $record, string $company, array $where, int $limit = 100, bool $lock = false, ?string $after = null): array;

    public function insert(ConnectionInterface $db, WorkflowRecord $record, string $company, array $data): stdClass;

    public function update(ConnectionInterface $db, WorkflowRecord $record, string $company, string $id, array $changes): void;

    public function delete(ConnectionInterface $db, WorkflowRecord $record, string $company, string $id): void;

    /** @return array<string,string> */
    public function subjectFieldTypes(ConnectionInterface $db, string $company, string $schemaId): array;

    public function markTaskForReassignment(ConnectionInterface $db, string $company, string $taskId): void;

    public function fence(ConnectionInterface $db, string $company, string $key): void;
}
