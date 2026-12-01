<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime\Actions;

use Closure;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\PrepareApprovers;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\DagEngine;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowExecutionStore;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Contracts\SafeExprEvaluatorPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Graph\GraphValidator;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowFingerprint;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class StartWorkflowAction
{
    public function __construct(private WorkflowAccess $access, private WorkflowRepository $store,
        private WorkflowFingerprint $fingerprint, private WorkflowExecutionStore $execution, private DagEngine $engine,
        private PrepareApprovers $approvers, private SafeExprEvaluatorPort $expressions) {}

    public function execute(string $definitionId, string $subjectType, string $subjectId, string $commandId, array $context, ?Closure $once = null): array
    {
        if (!ApprovalSpec::uuid($definitionId) || !ApprovalSpec::uuid($subjectId) || !GraphValidator::identifier($subjectType)
            || $commandId === '' || strlen($commandId) > 128) {
            throw new WorkflowProblem('WFL_INVALID_START');
        }
        $input = ['subject_type' => $subjectType, 'subject_id' => $subjectId, 'context' => $context];
        $auth = $this->access->prepare('proc.definition.edit', $input);
        $this->access->requireCompanyScope($auth);
        $key = $this->fingerprint->operation(['start', $auth->companyId, $auth->actorId, $definitionId, $commandId]);
        $hash = $this->fingerprint->digest($input);
        $encoded = $this->encodeContext($context);
        [$prior, $version] = $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($key, $definitionId): array {
            $prior = $this->store->find($db, Record::Instance, $actor->companyId, ['operation_id' => $key]);

            return [$prior, $prior === null ? $this->published($db, $actor->companyId, $definitionId) : null];
        });
        if ($prior !== null) {
            $recall = fn (): array => $this->replay($prior, $hash);

            return $once === null ? $recall() : $this->access->run($auth, fn (): array => $once($recall));
        }
        $plans = $this->approvers->forGraph($auth, json_decode($version->graph_json, true, flags: JSON_THROW_ON_ERROR), $auth->actorId, null);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($key, $hash, $version, $definitionId, $input, $encoded, $plans, $once): array {
            $write = function () use ($db, $actor, $key, $hash, $version, $definitionId, $input, $encoded, $plans): array {
                $company = $actor->companyId;
                $this->store->fence($db, $company, $key);
                $prior = $this->store->find($db, Record::Instance, $company, ['operation_id' => $key]);
                if ($prior !== null) {
                    return $this->replay($prior, $hash);
                }
                $current = $this->published($db, $company, $definitionId, true);
                if ($current->id !== $version->id) {
                    throw new WorkflowProblem('WFL_VERSION_CHANGED', 409);
                }
                if ($current->engine !== 'db_dag') {
                    throw new WorkflowProblem('WFL_ENGINE_UNAVAILABLE', 409);
                }
                $instance = $this->store->insert($db, Record::Instance, $company, [
                    'definition_id' => $definitionId, 'version_id' => $current->id, 'engine' => $current->engine,
                    'status' => 'running', 'operation_id' => $key, 'input_hash' => $hash, 'subject_type' => $input['subject_type'],
                    'subject_id' => $input['subject_id'], 'initiator_id' => $actor->actorId, 'context_json' => $encoded,
                ]);
                $run = $this->execution->fromRow($db, $actor, $instance, $plans);
                $document = $run->graph->document;
                if (isset($document['filter']) && !$this->expressions->evaluate($document['filter'], $run->variables(), $document['expression_schema'])) {
                    throw new WorkflowProblem('WFL_TRIGGER_FILTER_MISMATCH', 409);
                }
                $this->execution->event($run, 'proc.instance.started', ['definition_id' => $definitionId]);
                $this->engine->spawn($run, $run->graph->start);
                $this->engine->tick($run);

                return $this->execution->describe($instance);
            };

            return $once === null ? $write() : $once($write);
        });
    }

    private function published(ConnectionInterface $db, string $company, string $id, bool $lock = false): stdClass
    {
        $definition = $this->store->find($db, Record::Definition, $company, ['id' => $id, 'is_active' => true], $lock);
        if ($definition?->current_published_version_id === null) {
            throw new WorkflowProblem('WFL_PUBLISHED_VERSION_NOT_FOUND', 404);
        }

        return $this->store->find($db, Record::Version, $company, ['id' => $definition->current_published_version_id, 'status' => 'published'])
            ?? throw new WorkflowProblem('WFL_PUBLISHED_VERSION_NOT_FOUND', 404);
    }

    private function encodeContext(array $context): string
    {
        foreach ($context as $key => $value) {
            if (!in_array($key, ['subject', 'context'], true) || !is_array($value)) {
                throw new WorkflowProblem('WFL_INVALID_CONTEXT');
            }
        }
        $encoded = $this->fingerprint->encode((object) $context);
        if (strlen($encoded) > 65_536) {
            throw new WorkflowProblem('WFL_INVALID_CONTEXT');
        }

        return $encoded;
    }

    private function replay(stdClass $prior, string $hash): array
    {
        if ($prior->input_hash !== $hash) {
            throw new WorkflowProblem('idempotency_payload_mismatch', 409);
        }

        return $this->execution->describe($prior);
    }
}
