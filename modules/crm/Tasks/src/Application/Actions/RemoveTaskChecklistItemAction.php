<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Actions\RemoveChecklistItemAction as LegacyRemoveChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Dtos\RemoveChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.checklist.remove', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Remove a checklist item from a task')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{id}/checklist/{item}', successStatus: 204)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class RemoveTaskChecklistItemAction
{
    public function __construct(private LegacyRemoveChecklistItemAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] RemoveChecklistItemInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), strtolower($in->item));

        return new TasksPayloadOutput([]);
    }
}
