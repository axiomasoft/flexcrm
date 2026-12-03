<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Actions\AddChecklistItemAction as LegacyAddChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Dtos\AddChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.checklist.add', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Add a checklist item to a task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/checklist', successStatus: 201)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class AddTaskChecklistItemAction
{
    public function __construct(private LegacyAddChecklistItemAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] AddChecklistItemInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput([
            'id' => $this->action->execute(strtolower($in->id), $in->title, $in->sortOrder),
        ]);
    }
}
