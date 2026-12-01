<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services;

use DateTimeImmutable;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalAssignments;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalLocks;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApproverResolver;
use FlexCrm\Modules\DynamicProcesses\Application\Incident\Services\WorkflowIncidents;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class ApprovalWakeups
{
    public function __construct(private WorkflowRepository $store, private ApprovalLocks $locks, private WorkflowWakeups $wakeups,
        private ApproverResolver $approvers, private ApproverDirectory $directory, private ApprovalAssignments $assignments,
        private WorkflowTransitions $states, private WorkflowIncidents $incidents) {}

    public function handle(ConnectionInterface $db, WorkflowActor $actor, WakeupContext $lease): bool
    {
        $id = $lease->wakeup->entityId;
        $expected = $lease->wakeup->payload->epoch ?? null;
        $old = $this->store->find($db, Record::Assignment, $actor->companyId, ['id' => $id]);
        if ($old === null || !is_int($expected)) {
            return false;
        }
        [$run, $approval, $slots] = $this->locks->acquire($db, $actor, $old->approval_step_id);
        $row = array_column($slots, null, 'id')[$id];
        $deactivated = ($lease->wakeup->payload->deactivated ?? false) === true;
        if ($run->terminal() || $run->instance->status === 'failed' || $approval->status !== 'pending'
            || (int) $row->version !== $expected || !in_array($row->status, $deactivated ? ['pending', 'queued'] : ['pending'], true)
            || ($deactivated && $this->directory->isActive($db, $run->company, $row->effective_user_id))) {
            return false;
        }
        if ($lease->wakeup->type === Wakeup::ApprovalSla) {
            $this->wakeups->schedule($db, $run->company, Wakeup::ApprovalEscalate, $id.':'.$expected,
                'proc.approval_assignment', $id, new DateTimeImmutable(), ['epoch' => $expected]);

            return true;
        }

        $spec = ApprovalSpec::parse([
            'approvers' => [json_decode($row->spec_json, true, flags: JSON_THROW_ON_ERROR)],
            'forbid_self_approval' => $approval->forbid_self_approval,
        ], static fn (string $role): bool => true);
        try {
            $target = $this->approvers->local($db, $run->company, $run->instance->initiator_id, $run->instance->initiator_dept_id,
                $spec, array_column($slots, 'effective_user_id'), allowLocalOnly: true)[0];
        } catch (WorkflowProblem $error) {
            $this->states->fire($db, Record::Assignment, $row, 'escalated');
            $step = $this->store->find($db, Record::Step, $run->company, ['id' => $approval->step_id])
                ?? throw new LogicException('Workflow approval step is missing.');
            $this->incidents->openManual($run, $step, $deactivated ? 'APPROVER_DEACTIVATED' : $error->errorCode);
            if ($deactivated && $run->instance->subject_type === 'task') {
                $this->store->markTaskForReassignment($db, $run->company, $run->instance->subject_id);
            }

            return true;
        }
        $changes = [
            'effective_user_id' => $target['effective_user_id'], 'acting_mode' => 'escalated', 'version' => $expected + 1,
            'sla_due_at' => null,
        ];
        $this->store->update($db, Record::Assignment, $run->company, $id, $changes);
        foreach ($changes as $column => $value) {
            $row->{$column} = $value;
        }
        $this->assignments->notify($run, $row, 'proc.approval.rerouted');

        return true;
    }

    public function rerouteBatch(ConnectionInterface $db, WorkflowActor $actor, WakeupContext $lease): bool
    {
        $user = $lease->wakeup->entityId;
        $after = $lease->wakeup->payload->after ?? null;
        if (($after !== null && !ApprovalSpec::uuid($after)) || $this->directory->isActive($db, $actor->companyId, $user)) {
            return false;
        }
        $rows = $this->store->list($db, Record::Assignment, $actor->companyId, [
            'effective_user_id' => $user, 'status' => ['pending', 'queued'],
        ], 50, after: $after);
        foreach ($rows as $slot) {
            $this->wakeups->schedule($db, $actor->companyId, Wakeup::ApprovalEscalate, $slot->id.':'.$slot->version.':deactivated',
                'proc.approval_assignment', $slot->id, new DateTimeImmutable(), ['epoch' => (int) $slot->version, 'deactivated' => true]);
        }
        if (count($rows) === 50) {
            $last = $rows[49]->id;
            $this->wakeups->schedule($db, $actor->companyId, Wakeup::DeactivatedReroute, $user.':'.$last,
                'org.user', $user, new DateTimeImmutable(), ['after' => $last]);
        }

        return $rows !== [];
    }
}
