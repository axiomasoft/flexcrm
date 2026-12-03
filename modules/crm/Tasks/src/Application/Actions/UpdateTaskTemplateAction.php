<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.template.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task template')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/templates/{id}', successStatus: 204)]
#[RequiresPermission(TaskTemplateService::PERMISSION)]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class UpdateTaskTemplateAction
{
    public function __construct(private TaskTemplateService $templates) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateTaskTemplateInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if ($in->version < 1 || $in->title === '' || mb_strlen($in->title) > 255 || $in->nodes === [] || count($in->nodes) > 100) {
            throw PlanningInputMapper::invalid();
        }
        $this->templates->replace(strtolower($in->id), $in->version, $in->title, new TaskTemplateTree($in->nodes));

        return new TasksPayloadOutput([]);
    }
}
