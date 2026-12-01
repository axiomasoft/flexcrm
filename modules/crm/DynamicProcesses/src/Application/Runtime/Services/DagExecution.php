<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services;

use FlexCrm\Modules\DynamicProcesses\Domain\Graph\WorkflowGraph;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class DagExecution
{
    public WorkflowGraph $graph;
    public string $company;

    public function __construct(public ConnectionInterface $db, public WorkflowActor $actor,
        public stdClass $instance, public stdClass $version, public array $approvalPlans = [],
        public bool $allowLocalApprovers = false)
    {
        if ($instance->engine !== 'db_dag' || $version->engine !== 'db_dag') {
            throw new WorkflowProblem('WFL_ENGINE_UNAVAILABLE', 409);
        }
        $this->company = $actor->companyId;
        $this->graph = new WorkflowGraph(json_decode($version->graph_json, true, flags: JSON_THROW_ON_ERROR));
    }

    public function variables(): array
    {
        $data = json_decode($this->instance->context_json, true, flags: JSON_THROW_ON_ERROR);

        return [
            'subject' => ['id' => $this->instance->subject_id, 'type' => $this->instance->subject_type] + ($data['subject'] ?? []),
            'initiator' => ['id' => $this->instance->initiator_id, 'department_id' => $this->instance->initiator_dept_id],
            'context' => ['causation_depth' => (int) $this->instance->causation_depth] + ($data['context'] ?? []),
            'approval' => $data['approval'] ?? [],
        ];
    }

    public function terminal(): bool
    {
        return in_array($this->instance->status, ['completed', 'rejected', 'cancelled'], true);
    }
}
