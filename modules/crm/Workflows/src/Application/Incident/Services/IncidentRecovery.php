<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Incident\Services;

use FlexCrm\Modules\Workflows\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DagExecution;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowTransitions;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use LogicException;
use stdClass;

final readonly class IncidentRecovery
{
    public function __construct(private WorkflowRepository $store, private WorkflowTransitions $states,
        private DagEngine $engine) {}

    public function retry(DagExecution $run, stdClass $incident, int $attempt): void
    {
        $step = $this->step($run, $incident);
        $token = $this->token($run, $step);
        $approval = $this->approval($run, $step);
        $changes = ['version' => $run->instance->version + 1];
        if ($approval !== null) {
            $round = (int) $run->instance->current_round_no;
            if ($round >= (int) $run->version->max_rework_rounds) {
                throw WorkflowsProblems::fromCode('WFL_REWORK_LIMIT_REACHED', 409);
            }
            $changes['current_round_no'] = $round + 1;
            $this->cancelApproval($run, $approval);
            $this->states->fire($run->db, Record::Step, $step, 'cancelled');
            $this->states->fire($run->db, Record::Token, $token, 'active');
        } else {
            $this->states->fire($run->db, Record::Step, $step, 'running');
        }
        $this->store->update($run->db, Record::Incident, $run->company, $incident->id, ['retry_count' => $attempt, 'next_retry_at' => null]);
        $this->states->fire($run->db, Record::Instance, $run->instance, 'running', $changes);
        $this->engine->tick($run, $token);
        $result = $this->step($run, $incident);
        if (!in_array($result->status, ['failed', 'running'], true)) {
            $this->states->fire($run->db, Record::Incident, $incident, 'resolved', ['next_retry_at' => null]);
        }
    }

    public function skip(DagExecution $run, stdClass $incident): void
    {
        $step = $this->step($run, $incident);
        $next = $run->graph->outgoing[$step->node_id] ?? [];
        if (count($next) !== 1) {
            throw WorkflowsProblems::fromCode('WFL_INCIDENT_CANNOT_SKIP', 409);
        }
        $token = $this->token($run, $step);
        $approval = $this->approval($run, $step);
        if ($approval !== null) {
            $this->cancelApproval($run, $approval);
        }
        $this->states->fire($run->db, Record::Step, $step, 'completed');
        $this->states->fire($run->db, Record::Token, $token, 'active', ['current_node_id' => $next[0]['to']]);
        $this->states->fire($run->db, Record::Incident, $incident, 'resolved', ['next_retry_at' => null]);
        $this->states->fire($run->db, Record::Instance, $run->instance, 'running', ['version' => $run->instance->version + 1]);
        $this->engine->tick($run);
    }

    private function approval(DagExecution $run, stdClass $step): ?stdClass
    {
        return $this->store->find($run->db, Record::Approval, $run->company,
            ['step_id' => $step->id, 'status' => 'pending'], true);
    }

    private function cancelApproval(DagExecution $run, stdClass $approval): void
    {
        $slots = $this->store->list($run->db, Record::Assignment, $run->company, [
            'approval_step_id' => $approval->id, 'status' => ['pending', 'queued'],
        ], 100, true);
        foreach ($slots as $slot) {
            $this->states->fire($run->db, Record::Assignment, $slot, 'cancelled');
        }
        $this->states->fire($run->db, Record::Approval, $approval, 'cancelled');
    }

    private function token(DagExecution $run, stdClass $step): stdClass
    {
        return $this->store->find($run->db, Record::Token, $run->company, ['id' => $step->token_id])
            ?? throw new LogicException('Failed workflow token is missing.');
    }

    private function step(DagExecution $run, stdClass $incident): stdClass
    {
        return $this->store->find($run->db, Record::Step, $run->company, ['id' => $incident->step_id])
            ?? throw new LogicException('Workflow incident step is missing.');
    }
}
