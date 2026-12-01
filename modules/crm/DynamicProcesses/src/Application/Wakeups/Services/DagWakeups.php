<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services;

use DateTimeImmutable;
use FlexCrm\Modules\DynamicProcesses\Application\Incident\Services\IncidentRecovery;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry as Wakeup;
use Illuminate\Database\ConnectionInterface;

final readonly class DagWakeups
{
    public function __construct(private WorkflowRepository $store, private WorkflowExecutionStore $execution,
        private DagEngine $engine, private IncidentRecovery $recovery) {}

    public function handle(ConnectionInterface $db, WorkflowActor $actor, WakeupContext $lease): bool
    {
        $id = $lease->wakeup->entityId;
        if ($lease->wakeup->type === Wakeup::IncidentRetry) {
            return $this->retry($db, $actor, $id, $lease->wakeup->payload->attempt ?? null);
        }
        if ($this->store->find($db, Record::Instance, $actor->companyId, ['id' => $id]) === null) {
            return false;
        }
        $run = $this->execution->load($db, $actor, $id, allowLocalApprovers: true);
        if ($run->terminal() || ($run->instance->status === 'failed' && $lease->wakeup->type !== Wakeup::TimerFire)) {
            return false;
        }
        if ($lease->wakeup->type === Wakeup::TimerFire) {
            $stepId = $lease->wakeup->payload->step_id ?? null;
            if (!ApprovalSpec::uuid($stepId)) {
                return false;
            }
            $step = $this->store->find($db, Record::Step, $actor->companyId, [
                'id' => $stepId, 'instance_id' => $id, 'node_type' => 'timer', 'status' => 'waiting',
            ]);
            if ($step === null || $lease->wakeup->dedupeKey !== $step->id) {
                return false;
            }
            $input = json_decode($step->input_json, true, flags: JSON_THROW_ON_ERROR);
            if (new DateTimeImmutable($input['due_at']) > new DateTimeImmutable()) {
                return false;
            }
            $this->engine->advance($run, $step);
        }
        $this->engine->tick($run);

        return true;
    }

    private function retry(ConnectionInterface $db, WorkflowActor $actor, string $id, mixed $attempt): bool
    {
        $original = $this->store->find($db, Record::Incident, $actor->companyId, ['id' => $id]);
        if ($original === null || !is_int($attempt)) {
            return false;
        }
        $run = $this->execution->load($db, $actor, $original->instance_id, allowLocalApprovers: true);
        $incident = $this->store->find($db, Record::Incident, $actor->companyId, ['id' => $id], true);
        if ($incident === null || $incident->status !== 'retrying' || $run->instance->status !== 'failed'
            || $attempt !== (int) $incident->retry_count + 1 || $attempt > (int) $incident->max_retries) {
            return false;
        }
        $this->recovery->retry($run, $incident, $attempt);

        return true;
    }
}
