<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.recurrence.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a task recurrence rule')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/recurrence', successStatus: 201)]
#[RequiresPermission('tsk.task.create')]
#[RequiresEntitlement(featureKey: TaskDependencyService::FEATURE)]
final readonly class CreateTaskRecurrenceAction
{
    public function __construct(private RecurrenceRuleService $rules) {}

    #[\NoDiscard]
    public function execute(CreateTaskRecurrenceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if (
            $in->title === '' || mb_strlen($in->title) > 255
            || ($in->description !== null && mb_strlen($in->description) > 12000)
            || mb_strlen($in->rfc5545Rrule) > 2048 || $in->rfc5545Rrule === ''
            || mb_strlen($in->tzName) > 128 || $in->tzName === ''
            || mb_strlen($in->wallTime) > 8 || $in->wallTime === ''
            || !in_array($in->catchupPolicy, ['skip_missed', 'create_latest'], true)
        ) {
            throw PlanningInputMapper::invalid();
        }
        $anchor = DateTimeImmutable::createFromFormat('Y-m-d', $in->anchorLocalDate);
        if ($anchor === false || $anchor->format('Y-m-d') !== $in->anchorLocalDate) {
            throw PlanningInputMapper::invalid();
        }
        if ($in->untilLocalDate !== null) {
            $until = DateTimeImmutable::createFromFormat('Y-m-d', $in->untilLocalDate);
            if ($until === false || $until->format('Y-m-d') !== $in->untilLocalDate) {
                throw PlanningInputMapper::invalid();
            }
        }

        $fields = array_filter([
            'title' => $in->title,
            'description' => $in->description,
            'project_id' => PlanningInputMapper::uuidOrNull($in->projectId),
            'task_type_id' => PlanningInputMapper::uuidOrNull($in->taskTypeId),
            'rfc5545_rrule' => $in->rfc5545Rrule,
            'tz_name' => $in->tzName,
            'wall_time' => $in->wallTime,
            'anchor_local_date' => $in->anchorLocalDate,
            'until_local_date' => $in->untilLocalDate,
            'catchup_policy' => $in->catchupPolicy,
        ], static fn (mixed $v): bool => $v !== null);

        return new TasksPayloadOutput(['id' => $this->rules->create($fields), 'rule_version' => 1]);
    }
}
