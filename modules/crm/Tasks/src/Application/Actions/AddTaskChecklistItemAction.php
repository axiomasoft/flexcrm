<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Actions\AddChecklistItemAction as LegacyAddChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Dtos\AddChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
