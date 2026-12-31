<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\CreatedProjectOutput;
use FlexCrm\Modules\Projects\Application\Dtos\CreateProjectInput;

use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.create', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Create a project')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/projects', successStatus: 201)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateProjectAction
{
    public function __construct(private ProjectWorkspaceAction $projects) {}

    #[\NoDiscard]
    public function execute(CreateProjectInput $in, OperationContext $ctx): CreatedProjectOutput
    {
        if (preg_match('/\A[A-Z0-9_-]{2,16}\z/', $in->code) !== 1 || mb_strlen($in->name) > 255) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }
        $fields = self::mapFields($in);

        return $this->projects->create($ctx, $in, $fields);
    }

    /** @return array<string, mixed> */
    private static function mapFields(CreateProjectInput $in): array
    {
        $fields = ['code' => $in->code, 'name' => $in->name];
        $optional = [
            'description' => $in->description,
            'owner_id' => $in->ownerId !== null ? strtolower($in->ownerId) : null,
            'department_id' => $in->departmentId !== null ? strtolower($in->departmentId) : null,
            'group_id' => $in->groupId !== null ? strtolower($in->groupId) : null,
            'default_task_type_id' => $in->defaultTaskTypeId !== null ? strtolower($in->defaultTaskTypeId) : null,
            'auto_schedule_dag' => $in->autoScheduleDag,
            'status' => $in->status,
        ];
        foreach ($optional as $key => $val) {
            if ($val !== null || in_array($key, $in->providedFields, true)) {
                $fields[$key] = $val;
            }
        }

        return $fields;
    }
}
