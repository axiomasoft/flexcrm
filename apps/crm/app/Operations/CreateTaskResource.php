<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskFieldPaths;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class CreateTaskResource implements OperationResource
{
    /** SDK names and their access-matrix resource paths. */
    private const array FIELDS = [
        'taskId' => 'id', 'projectId' => 'project_id', 'sprintId' => 'sprint_id', 'stageId' => 'stage_id',
        'parentTaskId' => 'parent_task_id', 'taskTypeId' => 'task_type_id', 'assigneeUserId' => 'assignee_id',
        'requiresAcceptance' => 'requires_acceptance', 'plannedStartAtIso8601' => 'planned_start_at',
        'dueAtIso8601' => 'due_at', 'estimatedSeconds' => 'estimated_seconds', 'customFieldsJson' => 'custom_data',
    ];

    public function __construct(private AccessPipeline $access, private FieldPolicyEnforcer $fields, private StrictJsonLexicalGuard $json) {}

    public function prepare(CompiledOperationSpec $spec, ScopeContext $scope, array $input): PreparedAuthorization
    {
        if (count($spec->permissions) !== 1 || $spec->permissions[0]['resourceParam'] !== null || $spec->permissions[0]['entityType'] !== null) {
            throw new LogicException('Unsupported create-task permission declarations.');
        }
        $fields = $this->resourceRecord($input);
        $assignee = $fields['assignee_id'] ?? $scope->actorId;
        $paths = array_unique([...TaskFieldPaths::forRecord($fields), ...array_keys($this->resourceRecord($spec->outputSchema['properties']))]);
        return $this->access->prepare(
            $spec->permissions[0]['permissionKey'], array_values($paths), feature: $spec->entitlements[0]['featureKey'],
            input: $fields, resource: ['company_id' => $scope->scopeId, 'owner_id' => $assignee, 'assignee_id' => $assignee,
                'author_id' => $scope->actorId, 'pipeline_id' => $fields['project_id'] ?? null, 'stage' => $fields['stage_id'] ?? null],
        );
    }

    public function revalidate(ConnectionInterface $db, PreparedAuthorization $grant): void
    {
        // A newly created task has no prior resource revision to fence.
    }

    public function project(PreparedAuthorization $grant, array $payload): array
    {
        $visible = $this->fields->projectRead($grant->fields, $this->resourceRecord($payload));
        $result = [];
        foreach ($payload as $key => $_) {
            $path = self::FIELDS[$key] ?? $key;
            if (array_key_exists($path, $visible)) {
                $result[$key] = $visible[$path];
            }
        }
        return $result;
    }

    private function resourceRecord(array $input): array
    {
        $record = [];
        foreach ($input as $key => $value) {
            if ($key === 'customFieldsJson' && is_string($value) && trim($value) !== '') {
                if (!str_starts_with(ltrim($value), '{')) {
                    throw new DomainProblem(ProblemCategory::Validation, 'tasks.invalid_custom_fields', 'Custom fields must be a JSON object.');
                }
                $value = $this->json->decodeStrict($value);
            }
            $record[self::FIELDS[$key] ?? $key] = $value;
        }
        return $record;
    }
}
