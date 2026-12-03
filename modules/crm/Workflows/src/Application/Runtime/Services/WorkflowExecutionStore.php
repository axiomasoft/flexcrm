<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime\Services;

use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class WorkflowExecutionStore
{
    public function __construct(private WorkflowRepository $store, private WorkflowEvents $events) {}

    public function load(ConnectionInterface $db, WorkflowActor $actor, string $id, array $plans = [],
        bool $allowLocalApprovers = false): DagExecution
    {
        $instance = $this->store->find($db, Record::Instance, $actor->companyId, ['id' => $id], true)
            ?? throw WorkflowsProblems::fromCode('WFL_INSTANCE_NOT_FOUND', 404);

        return $this->fromRow($db, $actor, $instance, $plans, $allowLocalApprovers);
    }

    public function fromRow(ConnectionInterface $db, WorkflowActor $actor, stdClass $instance, array $plans = [],
        bool $allowLocalApprovers = false): DagExecution
    {
        $version = $this->store->find($db, Record::Version, $actor->companyId, ['id' => $instance->version_id])
            ?? throw WorkflowsProblems::fromCode('WFL_VERSION_NOT_FOUND', 404);

        return new DagExecution($db, $actor, $instance, $version, $plans, $allowLocalApprovers);
    }

    public function event(DagExecution $run, string $event, array $payload = []): void
    {
        $seq = ++$run->instance->event_sequence;
        $this->store->update($run->db, Record::Instance, $run->company, $run->instance->id, ['event_sequence' => $seq]);
        $this->events->emit($run->db, $run->actor, $event, 'proc:inst:'.$run->instance->id, $seq,
            ['instance_id' => $run->instance->id, 'version_id' => $run->instance->version_id] + $payload);
    }

    public function describe(stdClass $instance): array
    {
        return [
            'id' => $instance->id, 'definition_id' => $instance->definition_id, 'version_id' => $instance->version_id,
            'engine' => $instance->engine, 'status' => $instance->status, 'round' => (int) $instance->current_round_no,
            'revision' => (int) $instance->version, 'operation_id' => $instance->operation_id,
        ];
    }
}
