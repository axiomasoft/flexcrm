<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Incident\Services;

use DateTimeImmutable;
use FlexChassis\Outbox\Consumer\EqualJitterBackoff;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagExecution;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use stdClass;

final readonly class WorkflowIncidents
{
    public function __construct(private WorkflowRepository $store, private WorkflowTransitions $states,
        private WorkflowExecutionStore $execution, private WorkflowWakeups $wakeups) {}

    public function open(DagExecution $run, stdClass $step, string $code, bool $manual = false): void
    {
        $incident = $this->store->find($run->db, Record::Incident, $run->company, ['step_id' => $step->id], true);
        if ($incident === null) {
            $incident = $this->store->insert($run->db, Record::Incident, $run->company, [
                'instance_id' => $run->instance->id, 'step_id' => $step->id, 'error_code' => $code,
                'message' => $code, 'status' => $manual ? 'open_manual' : 'retrying',
            ]);
            $this->execution->event($run, 'proc.incident.opened', ['incident_id' => $incident->id, 'error_code' => $code]);
        }
        $this->states->fire($run->db, Record::Step, $step, 'failed');
        $this->states->fire($run->db, Record::Instance, $run->instance, 'failed', ['version' => $run->instance->version + 1]);
        if (!$manual) {
            $this->schedule($run, $incident);
        }
    }

    public function openManual(DagExecution $run, stdClass $step, string $code): void
    {
        $this->open($run, $step, $code, true);
    }

    public function schedule(DagExecution $run, stdClass $incident): void
    {
        $attempt = (int) $incident->retry_count + 1;
        if ($attempt > (int) $incident->max_retries) {
            $this->states->fire($run->db, Record::Incident, $incident, 'open_manual', ['next_retry_at' => null]);

            return;
        }
        $delay = EqualJitterBackoff::delaySeconds($attempt, 5000, 900000);
        $due = new DateTimeImmutable('+'.$delay.' seconds');
        $this->states->fire($run->db, Record::Incident, $incident, 'retrying', ['next_retry_at' => $due->format('c')]);
        $this->wakeups->schedule($run->db, $run->company, Wakeup::IncidentRetry, $incident->id.':'.$attempt,
            'proc.incident', $incident->id, $due, ['attempt' => $attempt]);
    }
}
