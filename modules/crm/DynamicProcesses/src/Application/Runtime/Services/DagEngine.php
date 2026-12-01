<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services;

use DateTimeImmutable;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApprovalAssignments;
use FlexCrm\Modules\DynamicProcesses\Application\Incident\Services\WorkflowIncidents;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Contracts\SafeExprEvaluatorPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use LogicException;
use stdClass;

final readonly class DagEngine
{
    public function __construct(private WorkflowRepository $store, private WorkflowTransitions $states,
        private WorkflowWakeups $wakeups, private WorkflowExecutionStore $execution, private ApprovalAssignments $approvals,
        private WorkflowIncidents $incidents, private SafeExprEvaluatorPort $expressions, private WorkflowFingerprint $fingerprint) {}

    public function spawn(DagExecution $run, string $node, array $extra = []): stdClass
    {
        return $this->store->insert($run->db, Record::Token, $run->company, [
            'instance_id' => $run->instance->id, 'current_node_id' => $node, 'status' => 'active',
        ] + $extra);
    }

    public function tick(DagExecution $run, ?stdClass $first = null): void
    {
        if ($run->terminal() || $run->instance->status === 'failed') {
            return;
        }
        for ($hop = 0; $hop < 10; $hop++) {
            $token = $first ?? $this->store->find($run->db, Record::Token, $run->company, ['instance_id' => $run->instance->id, 'status' => 'active']);
            $first = null;
            if ($token === null) {
                $this->settle($run);

                return;
            }
            $this->executeNode($run, $token);
            if ($run->terminal() || $run->instance->status === 'failed') {
                return;
            }
        }
        $this->wakeups->schedule($run->db, $run->company, Wakeup::StepResume, $run->instance->id.':'.(++$run->instance->version),
            'proc.instance', $run->instance->id, new DateTimeImmutable());
        $this->store->update($run->db, Record::Instance, $run->company, $run->instance->id, ['version' => $run->instance->version]);
    }

    private function executeNode(DagExecution $run, stdClass $token): void
    {
        $node = $run->graph->nodes[$token->current_node_id];
        $round = (int) $run->instance->current_round_no;
        $identity = ['instance_id' => $run->instance->id, 'token_id' => $token->id, 'node_id' => $node['id'], 'round_no' => $round];
        $step = $this->store->find($run->db, Record::Step, $run->company, $identity)
            ?? $this->store->insert($run->db, Record::Step, $run->company, $identity + [
                'node_type' => $node['type'], 'status' => 'running', 'idempotency_key' => $this->fingerprint->operation($identity),
            ]);
        $edges = $run->graph->outgoing[$node['id']] ?? [];
        try {
            switch ($node['type']) {
                case 'approval':
                    $this->approvals->create($run, $step, $node);
                    $this->wait($run, $step, $token);
                    return;
                case 'timer':
                    $due = new DateTimeImmutable('+'.$node['delay_seconds'].' seconds');
                    $this->states->fire($run->db, Record::Step, $step, 'waiting', [
                        'input_json' => $this->fingerprint->encode(['due_at' => $due->format('c')]),
                    ]);
                    $this->states->fire($run->db, Record::Token, $token, 'waiting');
                    $this->wakeups->schedule($run->db, $run->company, Wakeup::TimerFire, $step->id, 'proc.instance',
                        $run->instance->id, $due, ['step_id' => $step->id]);
                    return;
                case 'wait_event':
                case 'wait_callback':
                    $this->wait($run, $step, $token);
                    return;
                case 'decision':
                    $this->move($run, $token, $this->decision($run, $edges));
                    break;
                case 'fork':
                    $this->fork($run, $node, $token, $edges);
                    break;
                case 'join':
                    $this->join($run, $token, $edges[0]['to']);
                    break;
                case 'end':
                    $this->states->fire($run->db, Record::Token, $token, 'completed');
                    break;
                case 'reject':
                    $this->states->fire($run->db, Record::Step, $step, 'rejected');
                    $this->stop($run, 'rejected');
                    return;
                case 'action':
                    $this->execution->event($run, 'proc.action.requested', [
                        'step_id' => $step->id, 'action' => $node['action'], 'operation_id' => $step->idempotency_key,
                    ]);
                    // Completion here acknowledges the durable action intent.
                default:
                    $this->move($run, $token, $edges[0]['to']);
            }
            $this->states->fire($run->db, Record::Step, $step, 'completed');
        } catch (WorkflowProblem $error) {
            $this->incidents->open($run, $step, $error->errorCode);
        }
    }

    private function decision(DagExecution $run, array $edges): string
    {
        $otherwise = null;
        foreach ($edges as $edge) {
            if (!isset($edge['when'])) {
                $otherwise = $edge['to'];
            } elseif ($this->expressions->evaluate($edge['when'], $run->variables(), $run->graph->document['expression_schema'])) {
                return $edge['to'];
            }
        }

        return $otherwise ?? throw new LogicException('Decision default edge is missing.');
    }

    private function fork(DagExecution $run, array $node, stdClass $token, array $edges): void
    {
        $this->states->fire($run->db, Record::Token, $token, 'waiting_join', [
            'current_node_id' => $node['join'], 'arrived_branches' => 0, 'expected_branches' => count($edges),
        ]);
        foreach ($edges as $index => $edge) {
            $this->spawn($run, $edge['to'], ['parent_token_id' => $token->id, 'fork_node_id' => $node['id'], 'branch_index' => $index]);
        }
    }

    private function join(DagExecution $run, stdClass $token, string $next): void
    {
        $parent = $this->store->find($run->db, Record::Token, $run->company, [
            'id' => $token->parent_token_id, 'status' => 'waiting_join', 'current_node_id' => $token->current_node_id,
        ]) ?? throw new LogicException('Workflow branch joined a mismatched fork.');
        $this->states->fire($run->db, Record::Token, $token, 'joined');
        ++$parent->arrived_branches;
        if ((int) $parent->arrived_branches === (int) $parent->expected_branches) {
            $this->states->fire($run->db, Record::Token, $parent, 'active', [
                'current_node_id' => $next, 'arrived_branches' => $parent->arrived_branches,
            ]);
        } else {
            $this->store->update($run->db, Record::Token, $run->company, $parent->id, ['arrived_branches' => $parent->arrived_branches]);
        }
    }

    public function advance(DagExecution $run, stdClass $step, array $changes = []): void
    {
        $token = $this->store->find($run->db, Record::Token, $run->company, ['id' => $step->token_id, 'status' => 'waiting'])
            ?? throw new LogicException('Waiting workflow token is missing.');
        $this->states->fire($run->db, Record::Step, $step, 'completed', $changes);
        $this->move($run, $token, $run->graph->outgoing[$step->node_id][0]['to']);
    }

    private function wait(DagExecution $run, stdClass $step, stdClass $token): void
    {
        $this->states->fire($run->db, Record::Step, $step, 'waiting');
        $this->states->fire($run->db, Record::Token, $token, 'waiting');
    }

    private function move(DagExecution $run, stdClass $token, string $next): void
    {
        $this->states->fire($run->db, Record::Token, $token, 'active', ['current_node_id' => $next]);
    }

    private function settle(DagExecution $run): void
    {
        $waiting = $this->store->find($run->db, Record::Step, $run->company, [
            'instance_id' => $run->instance->id, 'status' => 'waiting', 'node_type' => 'approval',
        ]);
        $status = $waiting !== null ? 'waiting_approval' : (
            $this->store->find($run->db, Record::Token, $run->company, [
                'instance_id' => $run->instance->id, 'status' => ['waiting', 'waiting_join'],
            ]) !== null ? 'waiting_event' : 'completed');
        if ($run->instance->status === $status) {
            return;
        }
        $this->states->fire($run->db, Record::Instance, $run->instance, $status, ['version' => $run->instance->version + 1]);
        if ($status === 'completed') {
            $this->execution->event($run, 'proc.instance.completed');
        }
    }

    public function stop(DagExecution $run, string $status): void
    {
        $this->clear($run);
        $this->states->fire($run->db, Record::Instance, $run->instance, $status, ['version' => $run->instance->version + 1]);
        if ($status === 'cancelled') {
            $this->execution->event($run, 'proc.instance.cancelled');
        }
    }

    public function clear(DagExecution $run): void
    {
        foreach ($this->store->list($run->db, Record::Approval, $run->company,
            ['instance_id' => $run->instance->id, 'status' => 'pending'], 100, true) as $approval) {
            foreach ($this->store->list($run->db, Record::Assignment, $run->company,
                ['approval_step_id' => $approval->id, 'status' => ['pending', 'queued']], 100, true) as $slot) {
                $this->states->fire($run->db, Record::Assignment, $slot, 'cancelled');
                $this->wakeups->cancelApproval($run->db, $run->company, $slot->id, (int) $slot->version);
            }
            $this->states->fire($run->db, Record::Approval, $approval, 'cancelled');
        }
        foreach ([
            [Record::Step, ['running', 'waiting', 'failed']],
            [Record::Token, ['active', 'waiting', 'waiting_join']],
            [Record::Incident, ['retrying', 'open_manual']],
        ] as [$record, $statuses]) {
            $where = ['instance_id' => $run->instance->id, 'status' => $statuses];
            do {
                $rows = $this->store->list($run->db, $record, $run->company, $where);
                foreach ($rows as $row) {
                    $this->states->fire($run->db, $record, $row, 'cancelled');
                }
            } while (count($rows) === 100);
        }
    }
}
