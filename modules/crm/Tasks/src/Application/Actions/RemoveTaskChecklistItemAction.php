<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Actions\RemoveChecklistItemAction as LegacyRemoveChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Dtos\RemoveChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
