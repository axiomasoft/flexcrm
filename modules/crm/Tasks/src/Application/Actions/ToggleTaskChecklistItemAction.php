<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Actions\ToggleChecklistItemAction as LegacyToggleChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\ToggleChecklistItemInput;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.checklist.toggle', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Toggle a task checklist item completion state')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/checklist/{item}/toggle')]
#[ExposeMcp(name: 'tasks_toggle_checklist_item', description: 'Toggle a checklist item completed state on a task.')]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class ToggleTaskChecklistItemAction
{
    public function __construct(private LegacyToggleChecklistItemAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ToggleChecklistItemInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $item = strtolower($in->item);

        return new TasksPayloadOutput([
            'id' => $item,
            'is_completed' => $this->action->execute(strtolower($in->id), $item, $in->isCompleted),
        ]);
    }
}
