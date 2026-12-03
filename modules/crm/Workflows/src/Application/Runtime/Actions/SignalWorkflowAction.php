<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime\Actions;

use Closure;
use FlexCrm\Modules\Workflows\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Graph\GraphValidator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class SignalWorkflowAction
{
    public function __construct(private WorkflowAccess $access, private WorkflowRepository $store,
        private WorkflowExecutionStore $execution, private DagEngine $engine, private WorkflowFingerprint $fingerprint,
        private PrepareApprovers $approvers) {}

    public function execute(string $type, string $instanceId, string $signal, string $commandId, array $payload, ?Closure $once = null): array
    {
        if (!ApprovalSpec::uuid($instanceId) || !GraphValidator::identifier($signal)
            || $commandId === '' || strlen($commandId) > 128 || !in_array($type, ['wait_event', 'wait_callback'], true)) {
            throw WorkflowsProblems::fromCode('WFL_INVALID_SIGNAL');
        }
        $auth = $this->access->prepare('proc.definition.edit', ['signal' => $signal, 'payload' => $payload]);
        $this->access->requireCompanyScope($auth);
        $key = $this->fingerprint->operation([$type, $auth->companyId, $instanceId, $commandId]);
        $hash = $this->fingerprint->digest([$signal, $payload]);
        $encoded = $this->fingerprint->encode((object) $payload);
        if (strlen($encoded) > 65_536) {
            throw WorkflowsProblems::fromCode('WFL_INVALID_SIGNAL');
        }
        $snapshot = $this->access->run($auth, fn (ConnectionInterface $db, WorkflowActor $actor) => $this->execution->load($db, $actor, $instanceId));
        $plans = $this->approvers->forGraph($auth, $snapshot->graph->document,
            $snapshot->instance->initiator_id, $snapshot->instance->initiator_dept_id);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($type, $signal, $key, $hash, $encoded, $instanceId, $plans, $once): array {
            $write = function () use ($db, $actor, $type, $signal, $key, $hash, $encoded, $instanceId, $plans): array {
                $this->store->fence($db, $actor->companyId, $key);
                $run = $this->execution->load($db, $actor, $instanceId, $plans);
                $prior = $this->store->find($db, Record::Step, $run->company, ['signal_operation_id' => $key]);
                if ($prior !== null) {
                    if ($prior->signal_input_hash !== $hash) {
                        throw WorkflowsProblems::fromCode('idempotency_payload_mismatch', 409);
                    }

                    return $this->execution->describe($run->instance);
                }
                if ($run->terminal() || $run->instance->status === 'failed') {
                    throw WorkflowsProblems::fromCode('WFL_SIGNAL_NOT_EXPECTED', 409);
                }
                $nodes = array_filter($run->graph->nodes, static fn (array $node): bool => $node['type'] === $type && $node['signal'] === $signal);
                $step = $this->store->find($db, Record::Step, $run->company, [
                    'instance_id' => $instanceId, 'node_type' => $type, 'node_id' => array_keys($nodes), 'status' => 'waiting',
                ]) ?? throw WorkflowsProblems::fromCode('WFL_SIGNAL_NOT_EXPECTED', 409);
                $this->engine->advance($run, $step, ['signal_operation_id' => $key, 'signal_input_hash' => $hash, 'output_json' => $encoded]);
                $this->engine->tick($run);

                return $this->execution->describe($run->instance);
            };

            return $once === null ? $write() : $once($write);
        });
    }
}
