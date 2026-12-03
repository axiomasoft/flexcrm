<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\StateMachine;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use stdClass;

final readonly class WorkflowStateMachine implements WorkflowTransitions
{
    public function __construct(private WorkflowRepository $store, private StateMachineSqlGuard $guard) {}

    public function fire(ConnectionInterface $db, WorkflowRecord $record, stdClass $row, string $status, array $changes = []): void
    {
        if ($row->status === $status) {
            if ($changes !== []) {
                $this->store->update($db, $record, $row->company_id, $row->id, $changes);
            }
        } else {
            $graph = TransitionGraph::fromArray($this->rules($record));
            (new StateMachine($graph, $this->guard, $db, gucName: 'flexcrm.fsm_guard_token'))->fire($row, $status,
                fn () => $this->store->update($db, $record, $row->company_id, $row->id, ['status' => $status] + $changes));
        }
        foreach (['status' => $status] + $changes as $column => $value) {
            $row->{$column} = $value;
        }
    }

    private function rules(WorkflowRecord $record): array
    {
        return match ($record) {
            WorkflowRecord::Instance => [
                'running' => ['waiting_approval', 'waiting_event', 'completed', 'rejected', 'failed', 'cancelled'],
                'waiting_approval' => ['running', 'waiting_event', 'completed', 'rejected', 'failed', 'cancelled'],
                'waiting_event' => ['running', 'waiting_approval', 'completed', 'rejected', 'failed', 'cancelled'],
                'failed' => ['running', 'cancelled'],
            ],
            WorkflowRecord::Token => [
                'active' => ['waiting', 'waiting_join', 'joined', 'completed', 'cancelled'],
                'waiting' => ['active', 'cancelled'],
                'waiting_join' => ['active', 'cancelled'],
            ],
            WorkflowRecord::Step => [
                'running' => ['waiting', 'completed', 'failed', 'rejected', 'cancelled'],
                'waiting' => ['completed', 'failed', 'rejected', 'cancelled'],
                'failed' => ['running', 'completed', 'cancelled'],
            ],
            WorkflowRecord::Approval => ['pending' => ['approved', 'rejected_rework', 'rejected_final', 'cancelled']],
            WorkflowRecord::Assignment => [
                'queued' => ['pending', 'cancelled', 'cancelled_short_circuit', 'escalated'],
                'pending' => ['approved', 'rejected', 'escalated', 'cancelled', 'cancelled_short_circuit'],
            ],
            WorkflowRecord::Incident => [
                'retrying' => ['open_manual', 'resolved', 'cancelled'],
                'open_manual' => ['retrying', 'resolved', 'cancelled'],
            ],
            default => throw new LogicException('No workflow state machine exists for this record.'),
        };
    }
}
