<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class PlanningRecordService
{
    private const string PERMISSION = 'tsk.project.manage';

    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private PlanningRepository $records,
    ) {}

    /** @return list<array<string, mixed>> */
    public function page(PlanningResource $type, ?string $after): array
    {
        $grant = $this->access->prepare(self::PERMISSION, ['id', ...$type->fields()], feature: TaskAccess::FEATURE, collection: true);
        if (!in_array($grant->dataScope, ['company', 'holding_all', 'holding_subtree'], true) || $grant->condition !== []
            || $grant->stageScope !== [] || !in_array($grant->companyId, $grant->companyScopeIds, true)) {
            throw TaskRuleViolation::denied('authorization_denied', 'A company-wide planning scope is required.');
        }

        return $this->access->execute($grant, fn (): array => array_map(
            fn (array $row): array => $this->fields->projectRead($grant->fields, $row),
            $this->records->page($type, $grant->companyId, $after),
        ));
    }

    /** @return array<string, mixed> */
    public function read(PlanningResource $type, string $id): array
    {
        [$company, $actor, $record, $facts] = $this->snapshot($type, $id);
        $grant = $this->access->prepare(self::PERMISSION, ['id', ...$type->fields()], feature: TaskAccess::FEATURE, resource: $facts);
        $locked = $this->access->execute($grant, fn (): array => $this->lock($type, $company, $actor, $id, $record, $facts));

        return $this->fields->projectRead($grant->fields, $locked);
    }

    /** @param array<string, mixed> $input */
    public function create(PlanningResource $type, array $input): string
    {
        [$company, $actor, , $facts] = $this->snapshot($type, null, $input);
        $grant = $this->access->prepare(self::PERMISSION, array_keys($input), feature: TaskAccess::FEATURE, input: $input, resource: $facts);

        return $this->access->execute($grant, function () use ($type, $company, $actor, $input, $facts): string {
            self::checkSnapshot($this->facts($type, $company, $actor, $input, lock: true), $facts);

            return $this->records->insert($type, $company, $input);
        });
    }

    /** @param array<string, mixed> $input */
    public function update(PlanningResource $type, string $id, array $input): void
    {
        [$company, $actor, $record, $facts] = $this->snapshot($type, $id);
        $fields = array_keys($input);
        $grant = $this->access->prepare(self::PERMISSION, $fields, feature: TaskAccess::FEATURE, input: $input, resource: $facts);
        $proposed = $type === PlanningResource::Project
            ? array_replace($facts, array_intersect_key($input, array_flip(['owner_id', 'department_id'])))
            : $facts;
        $destination = $proposed === $facts ? null
            : $this->access->prepare(self::PERMISSION, $fields, feature: TaskAccess::FEATURE, input: $input, resource: $proposed);
        $this->access->execute($grant, function () use ($type, $company, $actor, $id, $record, $facts, $input, $destination): void {
            $this->lock($type, $company, $actor, $id, $record, $facts);
            self::checkEditable($type, $record);
            $write = fn () => $this->records->update($type, $company, $id, $input);
            if ($destination === null) {
                $write();
            } else {
                $this->access->execute($destination, $write);
            }
        });
    }

    public function delete(PlanningResource $type, string $id): void
    {
        [$company, $actor, $record, $facts] = $this->snapshot($type, $id);
        $grant = $this->access->prepare(self::PERMISSION, [], feature: TaskAccess::FEATURE, input: [], resource: $facts);
        $this->access->execute($grant, function () use ($type, $company, $actor, $id, $record, $facts): void {
            $this->lock($type, $company, $actor, $id, $record, $facts);
            self::checkEditable($type, $record);
            $this->records->delete($type, $company, $id);
        });
    }

    private function snapshot(PlanningResource $type, ?string $id, array $input = []): array
    {
        return $this->db->run(function () use ($type, $id, $input): array {
            $scope = $this->db->scope();
            $company = $scope->scopeId ?? throw TaskRuleViolation::denied('authorization_denied', 'An active company is required.');
            $actor = $scope->actorId ?? throw TaskRuleViolation::denied('authorization_denied', 'A planning actor is required.');
            $record = $id === null ? $input : $this->records->find($type, $company, $id);

            return [$company, $actor, $record, $this->facts($type, $company, $actor, $record)];
        });
    }

    private function lock(PlanningResource $type, string $company, string $actor, string $id, array $snapshot, array $facts): array
    {
        // Acquire the project row first for child operations.
        self::checkSnapshot($this->facts($type, $company, $actor, $snapshot, lock: true), $facts);
        $current = $this->records->find($type, $company, $id, lock: true);
        self::checkSnapshot($current, $snapshot);

        return $current;
    }

    private function facts(PlanningResource $type, string $company, string $actor, array $row, bool $lock = false): array
    {
        if ($type->belongsToProject()) {
            $row = $this->records->find(PlanningResource::Project, $company, $row['project_id'], $lock);
        }

        return [
            'company_id' => $company,
            'owner_id' => $type === PlanningResource::TaskType ? $actor : ($row['owner_id'] ?? null),
            'department_id' => $row['department_id'] ?? null,
        ];
    }

    private static function checkSnapshot(array $actual, array $expected): void
    {
        if ($actual !== $expected) {
            throw TaskRuleViolation::conflict('stale_version', 'The planning record changed. Refresh and retry.');
        }
    }

    private static function checkEditable(PlanningResource $type, array $row): void
    {
        if ($type === PlanningResource::TaskType && $row['source'] !== 'custom') {
            throw TaskRuleViolation::denied('authorization_denied', 'Only custom task types are editable here.');
        }
    }
}
