<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class ApprovalLocks
{
    public function __construct(private WorkflowRepository $store, private WorkflowExecutionStore $execution) {}

    /** @return array{\FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagExecution,stdClass,list<stdClass>} */
    public function acquire(ConnectionInterface $db, WorkflowActor $actor, string $stepId, array $plans = []): array
    {
        $step = $this->store->find($db, Record::Approval, $actor->companyId, ['id' => $stepId])
            ?? throw new WorkflowProblem('WFL_APPROVAL_NOT_FOUND', 404);
        $run = $this->execution->load($db, $actor, $step->instance_id, $plans);
        $approval = $this->store->find($db, Record::Approval, $actor->companyId, ['id' => $stepId], true)
            ?? throw new WorkflowProblem('WFL_APPROVAL_NOT_FOUND', 404);
        $slots = $this->store->list($db, Record::Assignment, $actor->companyId, ['approval_step_id' => $stepId], 100, true);
        usort($slots, static fn (stdClass $a, stdClass $b): int => $a->order_no <=> $b->order_no);

        return [$run, $approval, $slots];
    }
}
