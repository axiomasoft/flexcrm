<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Approval\Services;

use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class ApprovalLocks
{
    public function __construct(private WorkflowRepository $store, private WorkflowExecutionStore $execution) {}

    /** @return array{\FlexCrm\Modules\Workflows\Application\Runtime\Services\DagExecution,stdClass,list<stdClass>} */
    public function acquire(ConnectionInterface $db, WorkflowActor $actor, string $stepId, array $plans = []): array
    {
        $step = $this->store->find($db, Record::Approval, $actor->companyId, ['id' => $stepId])
            ?? throw WorkflowsProblems::fromCode('WFL_APPROVAL_NOT_FOUND', 404);
        $run = $this->execution->load($db, $actor, $step->instance_id, $plans);
        $approval = $this->store->find($db, Record::Approval, $actor->companyId, ['id' => $stepId], true)
            ?? throw WorkflowsProblems::fromCode('WFL_APPROVAL_NOT_FOUND', 404);
        $slots = $this->store->list($db, Record::Assignment, $actor->companyId, ['approval_step_id' => $stepId], 100, true);
        usort($slots, static fn (stdClass $a, stdClass $b): int => $a->order_no <=> $b->order_no);

        return [$run, $approval, $slots];
    }
}
