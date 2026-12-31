<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.template.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Archive a task template')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/templates/{id}', successStatus: 204)]
#[RequiresPermission(TaskTemplateService::PERMISSION)]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class DeleteTaskTemplateAction
{
    public function __construct(private TaskTemplateService $templates) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteTaskTemplateInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->templates->archive(strtolower($in->id));

        return new TasksPayloadOutput([]);
    }
}
