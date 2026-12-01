<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Actions;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalLocks;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalOutcome;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class DecideApprovalAction
{
    public function __construct(private WorkflowAccess $access, private ApprovalLocks $locks, private WorkflowRepository $store,
        private WorkflowTransitions $states, private WorkflowWakeups $wakeups, private ApprovalOutcome $outcome,
        private WorkflowFingerprint $fingerprint, private WorkflowExecutionStore $execution, private PrepareApprovers $approvers) {}

    public function execute(string $stepId, string $assignmentId, bool $approve, string $commandId): array
    {
        if (!ApprovalSpec::uuid($stepId) || !ApprovalSpec::uuid($assignmentId) || $commandId === '' || strlen($commandId) > 128) {
            throw new WorkflowProblem('WFL_INVALID_DECISION');
        }
        $auth = $this->access->prepare('proc.approval.decide', ['assignment_id' => $assignmentId, 'approved' => $approve], true);
        $this->access->requireApprovalScope($auth);
        $snapshot = $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($stepId, $assignmentId) {
            $slot = $this->store->find($db, Record::Assignment, $actor->companyId, ['id' => $assignmentId, 'approval_step_id' => $stepId])
                ?? throw new WorkflowProblem('WFL_ASSIGNMENT_NOT_FOUND', 404);
            if (!in_array($actor->actorId, [$slot->effective_user_id, $slot->original_user_id, $slot->acted_by_user_id], true)) {
                throw new WorkflowProblem('approval_slot_escalated', 409);
            }
            $step = $this->store->find($db, Record::Approval, $actor->companyId, ['id' => $stepId])
                ?? throw new WorkflowProblem('WFL_APPROVAL_NOT_FOUND', 404);

            return $this->execution->load($db, $actor, $step->instance_id);
        });
        $plans = $this->approvers->forGraph($auth, $snapshot->graph->document,
            $snapshot->instance->initiator_id, $snapshot->instance->initiator_dept_id);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($stepId, $assignmentId, $approve, $commandId, $plans): array {
            [$run, $approval, $slots] = $this->locks->acquire($db, $actor, $stepId, $plans);
            $row = $this->slot($slots, $assignmentId);
            $key = $this->fingerprint->operation(['decision', $run->company, $actor->actorId, $stepId, $assignmentId, $commandId]);
            $hash = $this->fingerprint->digest(['approved' => $approve]);
            if ($row->decision_operation_id === $key) {
                if ($row->decision_input_hash !== $hash) {
                    throw new WorkflowProblem('idempotency_payload_mismatch', 409);
                }

                return ['id' => $approval->id, 'status' => $approval->status, 'decision' => $row->status];
            }
            if ($row->effective_user_id !== $actor->actorId || $row->status !== 'pending'
                || $approval->status !== 'pending' || $run->terminal() || $run->instance->status === 'failed') {
                throw new WorkflowProblem('approval_slot_escalated', 409);
            }
            if ($approval->forbid_self_approval && $run->instance->initiator_id === $actor->actorId) {
                throw new WorkflowProblem('sod_violation', 403);
            }
            $decision = $approve ? 'approved' : 'rejected';
            $this->states->fire($db, Record::Assignment, $row, $decision, [
                'acted_by_user_id' => $actor->actorId, 'decision_operation_id' => $key, 'decision_input_hash' => $hash,
            ]);
            $this->wakeups->cancelApproval($db, $run->company, $row->id, (int) $row->version);
            $this->execution->event($run, 'proc.approval.decided', [
                'approval_step_id' => $stepId, 'assignment_id' => $row->id, 'decision' => $decision,
            ]);
            $this->outcome->settle($run, $approval, $slots);

            return ['id' => $approval->id, 'status' => $approval->status, 'decision' => $decision];
        });
    }

    private function slot(array $slots, string $id): stdClass
    {
        foreach ($slots as $row) {
            if ($row->id === $id) {
                return $row;
            }
        }

        throw new WorkflowProblem('WFL_ASSIGNMENT_NOT_FOUND', 404);
    }
}
