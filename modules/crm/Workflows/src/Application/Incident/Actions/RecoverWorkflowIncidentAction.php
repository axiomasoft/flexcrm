<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Incident\Actions;

use FlexCrm\Modules\Workflows\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\Workflows\Application\Incident\Services\IncidentRecovery;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class RecoverWorkflowIncidentAction
{
    public function __construct(private WorkflowAccess $access, private WorkflowRepository $store,
        private WorkflowExecutionStore $execution, private DagEngine $engine,
        private IncidentRecovery $recovery, private PrepareApprovers $approvers) {}

    public function execute(string $id, string $command): array
    {
        $auth = $this->access->prepare('proc.definition.edit', []);
        $this->access->requireCompanyScope($auth);
        $snapshot = $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($id) {
            $incident = $this->store->find($db, Record::Incident, $actor->companyId, ['id' => $id])
                ?? throw WorkflowsProblems::fromCode('WFL_INCIDENT_NOT_FOUND', 404);

            return $this->execution->load($db, $actor, $incident->instance_id);
        });
        $plans = $command === 'cancel' ? [] : $this->approvers->forGraph($auth, $snapshot->graph->document,
            $snapshot->instance->initiator_id, $snapshot->instance->initiator_dept_id);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($id, $snapshot, $command, $plans): array {
            $run = $this->execution->load($db, $actor, $snapshot->instance->id, $plans);
            $incident = $this->store->find($db, Record::Incident, $actor->companyId, ['id' => $id], true);
            if ($run->instance->status !== 'failed' || !in_array($incident?->status, ['open_manual', 'retrying'], true)) {
                throw WorkflowsProblems::fromCode('WFL_INCIDENT_NOT_OPEN', 409);
            }
            match ($command) {
                'retry' => $this->recovery->retry($run, $incident, (int) $incident->retry_count),
                'skip' => $this->recovery->skip($run, $incident),
                'cancel' => $this->engine->stop($run, 'cancelled'),
                default => throw WorkflowsProblems::fromCode('WFL_INVALID_INCIDENT_COMMAND'),
            };

            return $this->execution->describe($run->instance);
        });
    }
}
