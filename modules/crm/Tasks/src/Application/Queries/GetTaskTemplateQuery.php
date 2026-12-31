<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.template.get', mutation: false, summary: 'Get a task template by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/templates/{id}')]
#[RequiresPermission(TaskTemplateService::PERMISSION)]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class GetTaskTemplateQuery
{
    public function __construct(private TaskTemplateService $templates) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskTemplateInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->templates->read(strtolower($in->id)));
    }
}
