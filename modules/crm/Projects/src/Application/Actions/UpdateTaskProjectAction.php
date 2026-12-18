<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Projects\Application\Dtos\UpdateProjectInput as LegacyUpdateProjectInput;

use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class UpdateTaskProjectAction
{
    public function __construct(private ProjectWorkspaceAction $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] LegacyUpdateProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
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
            'visibility' => $in->visibility,
            'retry_operation_id' => $in->retryOperationId,
        ];
        $fields = [];
        foreach ($map as $key => $val) {
            if ($in->providedFields !== [] ? (in_array($key, $in->providedFields, true) || $val !== null) : $val !== null) {
                $fields[$key] = $val;
            }
        }
        if ($fields === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }
        $this->projects->change($ctx, strtolower($in->id), 'update', $fields, $in->expectedVersion);

        return new ProjectsPayloadOutput([]);
    }
}
