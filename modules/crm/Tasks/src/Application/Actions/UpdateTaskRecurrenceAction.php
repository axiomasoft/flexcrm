<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.recurrence.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task recurrence rule')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/recurrence/{id}')]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class UpdateTaskRecurrenceAction
{
    public function __construct(private RecurrenceRuleService $rules) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateTaskRecurrenceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if ($in->ruleVersion < 1) {
            throw PlanningInputMapper::invalid();
        }
        $changes = [];
        if ($in->futureTemplate !== null) {
            if ($in->futureTemplate === [] || array_diff_key($in->futureTemplate, ['title' => true, 'description' => true]) !== []) {
                throw PlanningInputMapper::invalid();
            }
            if (array_key_exists('title', $in->futureTemplate)
                && (!is_string($in->futureTemplate['title']) || $in->futureTemplate['title'] === '' || mb_strlen($in->futureTemplate['title']) > 255)) {
                throw PlanningInputMapper::invalid();
            }
            if (array_key_exists('description', $in->futureTemplate) && $in->futureTemplate['description'] !== null
                && (!is_string($in->futureTemplate['description']) || mb_strlen($in->futureTemplate['description']) > 12000)) {
                throw PlanningInputMapper::invalid();
            }
            $changes = $in->futureTemplate;
        }
        if ($in->status !== null) {
            if (!in_array($in->status, ['active', 'paused', 'archived'], true)) {
                throw PlanningInputMapper::invalid();
            }
            $changes['status'] = $in->status;
        }

        if (!in_array($in->scope, ['future', 'existing_occurrence'], true)) {
            throw PlanningInputMapper::invalid();
        }
        if ($in->scope === 'existing_occurrence' && ($in->occurrenceKey === null || trim($in->occurrenceKey) === '')) {
            throw PlanningInputMapper::invalid();
        }

        $id = strtolower($in->id);
        $version = $this->rules->update($id, $in->ruleVersion, $changes, $in->scope, $in->occurrenceKey);

        return new TasksPayloadOutput(['id' => $id, 'rule_version' => $version]);
    }
}
