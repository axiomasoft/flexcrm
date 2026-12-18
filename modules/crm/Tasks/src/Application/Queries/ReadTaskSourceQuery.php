<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Tasks\Application\Dtos\ReadTaskSourceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\{TaskRuleViolation, TaskSnapshot};
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\CreateTaskFromSourceRepository;
use FlexCrm\Sdk\Attributes\{ExposeRest, FromRoute, HttpMethod, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.read_source', mutation: false, summary: 'Read an authorized task origin')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/tasks/{id}/source')]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: TaskAccess::FEATURE)]
final readonly class ReadTaskSourceQuery
{
    public function __construct(private TaskAccess $tasks, private CreateTaskFromSourceRepository $origins) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ReadTaskSourceInput $input, OperationContext $ctx): TasksPayloadOutput
    {
        [$task, $grant] = $this->authorize(strtolower($input->id));
        $read = function (TaskSnapshot $current) use ($grant, $ctx): ?array {
            $this->origins->assertScope($grant, $ctx);

            return $this->origins->source($current->companyId, $current->id);
        };
        $source = $this->tasks->withLockedTask($task, $grant, $read);
        if (!$source) {
            return new TasksPayloadOutput(['state' => 'unavailable']);
        }
        $budget = WireDeadlineBudget::start(min(1500, $ctx->remainingBudgetMs(hrtime(true))));
        try {
            $confirmed = $this->origins->confirm($grant, $ctx, $source, $budget);
        } catch (TaskRuleViolation|WireError|DomainProblem) {
            return new TasksPayloadOutput(['state' => 'unavailable']);
        }
        if ($this->tasks->withLockedTask($task, $grant, $read) !== $source || !$budget->remainingMs()) {
            return new TasksPayloadOutput(['state' => 'unavailable']);
        }

        return new TasksPayloadOutput(['state' => 'available', 'source' => $confirmed['source']]);
    }

    public function requireVisible(string $id): void
    {
        [$snapshot, $grant] = $this->authorize($id);
        $this->tasks->withLockedTask($snapshot, $grant, static function (): void {});
    }

    private function authorize(string $id): array
    {
        try {
            $snapshot = $this->tasks->snapshot($id);
            $grant = $this->tasks->authorize($snapshot, 'tsk.task.view', input: null, fields: ['id']);
            if (!$grant->staleEntitlements && $grant->fields->mode('id')->covers(FieldPolicyMode::ReadOnly)) {
                return [$snapshot, $grant];
            }
        } catch (TaskRuleViolation|WireError|DomainProblem $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if (!in_array($status, [403, 404], true)) {
                throw $error;
            }
        }
        throw TaskRuleViolation::notFound('task_not_found', 'Task unavailable.');
    }
}
