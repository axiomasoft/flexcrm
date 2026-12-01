<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Actions\StartWorkflowAction;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowRuntimePort;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class DbDagWorkflowRuntime implements WorkflowRuntimePort
{
    public function __construct(private StartWorkflowAction $start, private WorkflowAccess $access,
        private WorkflowExecutionStore $execution, private WorkflowRepository $store, private DagEngine $engine) {}

    public function startInstance(string $definitionId, string $subjectType, string $subjectId, string $commandId, array $context = []): array
    {
        return $this->start->execute($definitionId, $subjectType, $subjectId, $commandId, $context);
    }

    public function cancelInstance(string $instanceId): array
    {
        $this->assertId($instanceId);
        $auth = $this->access->prepare('proc.definition.edit', []);
        $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($instanceId): array {
            $run = $this->execution->load($db, $actor, $instanceId);
            if (!$run->terminal()) {
                $this->engine->stop($run, 'cancelled');
            } elseif ($run->instance->status !== 'cancelled') {
                throw new WorkflowProblem('WFL_INSTANCE_TERMINAL', 409);
            }

            return $this->execution->describe($run->instance);
        });
    }

    public function describeInstance(string $instanceId): array
    {
        $this->assertId($instanceId);
        $auth = $this->access->prepare('proc.definition.view');
        $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($instanceId): array {
            $row = $this->store->find($db, Record::Instance, $actor->companyId, ['id' => $instanceId])
                ?? throw new WorkflowProblem('WFL_INSTANCE_NOT_FOUND', 404);

            return $this->execution->describe($row);
        });
    }

    private function assertId(string $id): void
    {
        if (!ApprovalSpec::uuid($id)) {
            throw new WorkflowProblem('WFL_INVALID_INSTANCE');
        }
    }
}
