<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Projects\Application\Dtos\UpdateProjectInput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.update', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Update a project')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/projects/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class UpdateProjectAction
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        $map = [
            'code' => $in->code,
            'name' => $in->name,
            'description' => $in->description,
            'owner_id' => $in->ownerId !== null ? strtolower($in->ownerId) : null,
            'department_id' => $in->departmentId !== null ? strtolower($in->departmentId) : null,
            'group_id' => $in->groupId !== null ? strtolower($in->groupId) : null,
            'default_task_type_id' => $in->defaultTaskTypeId !== null ? strtolower($in->defaultTaskTypeId) : null,
            'auto_schedule_dag' => $in->autoScheduleDag,
            'status' => $in->status,
        ];
        $fields = [];
        foreach ($map as $key => $val) {
            if ($in->providedFields !== [] ? in_array($key, $in->providedFields, true) : $val !== null) {
                $fields[$key] = $val;
            }
        }
        if ($fields === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }
        $this->projects->updateProject(strtolower($in->id), $fields);

        return new ProjectsPayloadOutput([]);
    }
}
