<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateMalformedStringException;
use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Dtos\InstantiateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Actions\InstantiateTaskTemplateAction as LegacyInstantiateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.template.instantiate', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Instantiate tasks from a saved template')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/templates/{id}/instantiate', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/templates/instantiate', allowedCallers: ['crm', 'workflows', 'ai'])]
#[ExposeMcp(name: 'tasks_create_from_template', description: 'Instantiate a task hierarchy from a saved template.')]
#[RequiresPermission(TaskTemplateService::PERMISSION)]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class InstantiateTaskTemplateAction
{
    public function __construct(private LegacyInstantiateTaskTemplateAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] InstantiateTaskTemplateInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $projectId = PlanningInputMapper::requireUuid($in->projectId);
        if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:0[0-9]|1[0-9]|2[0-3]):[0-5][0-9])\z/', $in->anchorAt) !== 1) {
            throw PlanningInputMapper::invalid();
        }
        try {
            $anchor = new DateTimeImmutable($in->anchorAt);
        } catch (DateMalformedStringException) {
            throw PlanningInputMapper::invalid();
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw PlanningInputMapper::invalid();
        }

        return new TasksPayloadOutput($this->action->execute(strtolower($in->id), $projectId, $anchor));
    }
}
