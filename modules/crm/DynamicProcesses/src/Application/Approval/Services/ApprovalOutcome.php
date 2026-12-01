<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagExecution;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\WeightedQuorum;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use LogicException;
use stdClass;

final readonly class ApprovalOutcome
{
    public function __construct(private WorkflowRepository $store, private WorkflowTransitions $states,
        private WorkflowWakeups $wakeups, private DagEngine $engine, private WeightedQuorum $quorum,
        private ApprovalAssignments $assignments, private WorkflowFingerprint $fingerprint) {}

    public function settle(DagExecution $run, stdClass $approval, array $slots): void
    {
        $result = $this->quorum->outcome($slots, (int) $approval->quorum_weight);
        if ($result === 'pending') {
            if ($approval->topology === 'sequential' && !in_array('pending', array_column($slots, 'status'), true)) {
                foreach ($slots as $slot) {
                    if ($slot->status === 'queued') {
                        $this->assignments->activate($run, $slot, $run->graph->nodes[$approval->node_id]);
                        break;
                    }
                }
            }

            return;
        }

        $round = (int) $run->instance->current_round_no;
        $rework = $result === 'rejected' && $approval->rework_policy !== 'none'
            && $round < (int) $run->version->max_rework_rounds;
        $status = $result === 'approved' ? 'approved' : ($rework ? 'rejected_rework' : 'rejected_final');
        $this->states->fire($run->db, Record::Approval, $approval, $status, ['version' => $approval->version + 1]);
        foreach ($slots as $slot) {
            if (in_array($slot->status, ['queued', 'pending'], true)) {
                $this->states->fire($run->db, Record::Assignment, $slot, 'cancelled_short_circuit');
                $this->wakeups->cancelApproval($run->db, $run->company, $slot->id, (int) $slot->version);
            }
        }
        $step = $this->store->find($run->db, Record::Step, $run->company, ['id' => $approval->step_id])
            ?? throw new LogicException('Workflow approval step is missing.');
        $data = json_decode($run->instance->context_json, true, flags: JSON_THROW_ON_ERROR);
        $data['approval'] = ['approved' => $result === 'approved', 'round' => $round];
        $encoded = $this->fingerprint->encode($data);
        $this->states->fire($run->db, Record::Instance, $run->instance, 'running', [
            'context_json' => $encoded, 'version' => $run->instance->version + 1,
        ]);
        if ($result === 'approved') {
            $this->engine->advance($run, $step);
        } else {
            $this->states->fire($run->db, Record::Step, $step, 'rejected');
            if (!$rework) {
                $this->engine->stop($run, 'rejected');

                return;
            }
            if ($approval->rework_policy === 'restart_all') {
                $this->engine->clear($run);
                $this->engine->spawn($run, $run->graph->start);
            } else {
                $token = $this->store->find($run->db, Record::Token, $run->company, ['id' => $step->token_id])
                    ?? throw new LogicException('Workflow rework token is missing.');
                $this->states->fire($run->db, Record::Token, $token, 'active');
            }
            $run->instance->current_round_no = $round + 1;
            $this->store->update($run->db, Record::Instance, $run->company, $run->instance->id, ['current_round_no' => $round + 1]);
        }
        $this->engine->tick($run);
    }
}
