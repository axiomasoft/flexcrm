<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Actions;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalAssignments;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalLocks;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\DelegationChain;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class DelegateApprovalAction
{
    public function __construct(private WorkflowAccess $access, private ApprovalLocks $locks, private ApproverDirectory $directory,
        private WorkflowRepository $store, private WorkflowWakeups $wakeups, private ApprovalAssignments $assignments) {}

    public function execute(string $stepId, string $assignmentId, string $target, int $version): array
    {
        if (!ApprovalSpec::uuid($stepId) || !ApprovalSpec::uuid($assignmentId) || !ApprovalSpec::uuid($target) || $version < 1) {
            throw new WorkflowProblem('WFL_INVALID_DELEGATION');
        }
        $auth = $this->access->prepare('proc.approval.delegate', [
            'assignment_id' => $assignmentId, 'target_user_id' => $target, 'version' => $version,
        ], true);
        $this->access->requireApprovalScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($stepId, $assignmentId, $target, $version): array {
            [$run, $approval, $slots] = $this->locks->acquire($db, $actor, $stepId);
            $byId = array_column($slots, null, 'id');
            $row = $byId[$assignmentId] ?? throw new WorkflowProblem('WFL_ASSIGNMENT_NOT_FOUND', 404);
            if ($approval->status !== 'pending' || $row->status !== 'pending' || (int) $row->version !== $version
                || $row->effective_user_id !== $actor->actorId || $run->terminal() || $run->instance->status === 'failed') {
                throw new WorkflowProblem('approval_slot_escalated', 409);
            }
            if (!$approval->allow_delegation || ($approval->forbid_self_approval && $target === $run->instance->initiator_id)) {
                throw new WorkflowProblem('sod_violation', 403);
            }
            $prior = trim($row->delegation_chain_ids, '{}');
            $chain = DelegationChain::extend($prior === '' ? [] : explode(',', $prior), $row->original_user_id, $row->effective_user_id, $target);
            if (!$this->directory->isActive($db, $run->company, $target) || in_array($target, array_column($slots, 'effective_user_id'), true)) {
                throw new WorkflowProblem('NO_ELIGIBLE_APPROVER');
            }
            $changes = [
                'effective_user_id' => $target, 'acting_mode' => 'delegated', 'version' => $version + 1,
                'delegation_chain_ids' => '{'.implode(',', $chain).'}',
            ];
            $this->store->update($db, Record::Assignment, $run->company, $row->id, $changes);
            $this->wakeups->cancelApproval($db, $run->company, $row->id, $version);
            foreach ($changes as $column => $value) {
                $row->{$column} = $value;
            }
            $this->assignments->notify($run, $row, 'proc.approval.rerouted');

            return ['id' => $row->id, 'version' => $row->version, 'effective_user_id' => $row->effective_user_id];
        });
    }
}
