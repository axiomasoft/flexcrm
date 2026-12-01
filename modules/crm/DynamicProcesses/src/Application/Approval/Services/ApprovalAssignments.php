<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Services;

use DateTimeImmutable;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagExecution;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use stdClass;

final readonly class ApprovalAssignments
{
    public function __construct(private WorkflowRepository $store, private WorkflowTransitions $states,
        private WorkflowWakeups $wakeups, private WorkflowExecutionStore $execution, private ApproverResolver $resolver,
        private ApproverDirectory $directory, private WorkflowFingerprint $fingerprint) {}

    public function create(DagExecution $run, stdClass $step, array $node): void
    {
        $spec = ApprovalSpec::parse($node, static fn (string $role): bool => true);
        $slots = $run->approvalPlans[$node['id']] ?? $this->resolver->local(
            $run->db, $run->company, $run->instance->initiator_id, $run->instance->initiator_dept_id, $spec,
            allowLocalOnly: $run->allowLocalApprovers);
        if (is_string($slots)) {
            throw new WorkflowProblem($slots);
        }
        foreach ($slots as $slot) {
            if (!$this->directory->isActive($run->db, $run->company, $slot['effective_user_id'])) {
                throw new WorkflowProblem('NO_ELIGIBLE_APPROVER');
            }
        }
        $due = $this->deadline($spec->slaSeconds);
        $approval = $this->store->insert($run->db, Record::Approval, $run->company, [
            'instance_id' => $run->instance->id, 'step_id' => $step->id, 'node_id' => $node['id'],
            'round_no' => $step->round_no, 'topology' => $spec->topology, 'quorum_weight' => $spec->quorum,
            'total_weight' => $spec->total, 'rework_policy' => $spec->rework, 'allow_delegation' => $spec->allowDelegation,
            'forbid_self_approval' => $spec->forbidSelf, 'status' => 'pending', 'sla_due_at' => $due?->format('c'),
        ]);
        $pending = [];
        foreach ($slots as $index => $slot) {
            $active = $spec->topology !== 'sequential' || $index === 0;
            $row = $this->store->insert($run->db, Record::Assignment, $run->company, [
                'approval_step_id' => $approval->id, 'order_no' => $index + 1, 'status' => $active ? 'pending' : 'queued',
                'sla_due_at' => $active ? $due?->format('c') : null, 'spec_json' => $this->fingerprint->encode($slot['spec']),
            ] + array_intersect_key($slot, array_flip(['weight', 'original_user_id', 'effective_user_id', 'acting_mode', 'absence_ref_id'])));
            if ($active) {
                $pending[] = $row;
            }
        }
        foreach ($pending as $row) {
            $this->notify($run, $row);
        }
    }

    public function activate(DagExecution $run, stdClass $row, array $node): void
    {
        $due = $this->deadline($node['sla_seconds'] ?? null);
        $this->states->fire($run->db, Record::Assignment, $row, 'pending', ['sla_due_at' => $due?->format('c')]);
        $this->notify($run, $row);
    }

    public function notify(DagExecution $run, stdClass $row, string $event = 'proc.approval.assigned'): void
    {
        $this->execution->event($run, $event, [
            'approval_step_id' => $row->approval_step_id, 'assignment_id' => $row->id,
            'effective_user_id' => $row->effective_user_id,
        ]);
        if ($row->sla_due_at !== null && $row->status === 'pending') {
            $this->wakeups->schedule($run->db, $run->company, Wakeup::ApprovalSla, $row->id.':'.$row->version,
                'proc.approval_assignment', $row->id, new DateTimeImmutable($row->sla_due_at), ['epoch' => (int) $row->version]);
        }
    }

    private function deadline(?int $seconds): ?DateTimeImmutable
    {
        return $seconds === null ? null : new DateTimeImmutable('+'.$seconds.' seconds');
    }
}
