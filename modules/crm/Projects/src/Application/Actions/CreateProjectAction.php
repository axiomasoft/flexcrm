<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\CreatedProjectOutput;
use FlexCrm\Modules\Projects\Application\Dtos\CreateProjectInput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.create', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Create a project')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/projects', successStatus: 201)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateProjectAction
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(CreateProjectInput $in, OperationContext $ctx): CreatedProjectOutput
    {
        if (preg_match('/\A[A-Z0-9_-]{2,16}\z/', $in->code) !== 1 || mb_strlen($in->name) > 255) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }
        $fields = self::mapFields($in);

        return new CreatedProjectOutput($this->projects->createProject($fields));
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
