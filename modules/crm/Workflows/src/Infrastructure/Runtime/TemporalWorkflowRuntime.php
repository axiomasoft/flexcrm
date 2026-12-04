<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Temporal SDK adapter (`temporalio/sdk-php`) enforcing `WorkflowIdReusePolicy::RejectDuplicate`
 * for long-running workflows and saga compensations.
 */
final readonly class TemporalWorkflowRuntime implements WorkflowRuntime
{
    public const string DEFAULT_TASK_QUEUE = 'flexcrm-workflows-crm';

    /** @var string Canonical `Temporal\Client\WorkflowOptions::workflowIdReusePolicy` value */
    public const string WORKFLOW_ID_REUSE_POLICY = 'WorkflowIdReusePolicy::RejectDuplicate';

    /** @var int Numeric enum value of `Temporal\Api\Enums\V1\WorkflowIdReusePolicy::WORKFLOW_ID_REUSE_POLICY_REJECT_DUPLICATE` */
    public const int REUSE_POLICY_REJECT_DUPLICATE = 3;

    /**
     * @param (Closure(array<string, mixed>): array{run_id: string, workflow_id: string})|null $starterBridge
     * @param (Closure(string, string, array<string, mixed>): void)|null $signalBridge
     * @param (Closure(string, string): void)|null $cancelBridge
     * @param (Closure(string, array<string, mixed>, WorkflowExecution): void)|null $intentEnqueuer
     */
    public function __construct(
        private WorkflowExecutionRepository $executions,
        private ?object $temporalClient = null,
        private string $taskQueue = self::DEFAULT_TASK_QUEUE,
        private ?Closure $starterBridge = null,
        private ?Closure $signalBridge = null,
        private ?Closure $cancelBridge = null,
        private ?ConnectionInterface $db = null,
        private ?Closure $intentEnqueuer = null,
    ) {}

    public function backendCode(): string
    {
        return 'temporal';
    }

    /**
     * Builds deterministic Temporal workflow options enforcing `WorkflowIdReusePolicy::RejectDuplicate`.
     *
     * @return array{
     *   workflow_id: string,
     *   task_queue: string,
     *   id_reuse_policy: string,
     *   id_reuse_policy_code: int,
     *   sdk_options: object|null
     * }
     */
    #[\NoDiscard]
    public function buildWorkflowOptions(
        string $companyId,
        string $definitionId,
        string $entityType,
        string $entityId,
    ): array {
        $workflowId = sprintf('flexcrm:%s:%s:%s:%s', $companyId, $definitionId, $entityType, $entityId);
        $sdkOptions = null;

        if (class_exists('Temporal\\Client\\WorkflowOptions') && class_exists('Temporal\\Common\\IdReusePolicy')) {
            /** @var object $opts */
            $opts = \Temporal\Client\WorkflowOptions::new()
                ->withWorkflowId($workflowId)
                ->withTaskQueue($this->taskQueue)
                ->withWorkflowIdReusePolicy(\Temporal\Common\IdReusePolicy::POLICY_REJECT_DUPLICATE);
            $sdkOptions = $opts;
        }

        return [
            'workflow_id' => $workflowId,
            'task_queue' => $this->taskQueue,
            'id_reuse_policy' => self::WORKFLOW_ID_REUSE_POLICY,
            'id_reuse_policy_code' => self::REUSE_POLICY_REJECT_DUPLICATE,
            'sdk_options' => $sdkOptions,
        ];
    }

    #[\NoDiscard]
    public function startExecution(
        WorkflowDefinitionVersion $version,
        string $entityType,
        string $entityId,
        CausationEnvelope $envelope,
        OperationContext $ctx,
        array $context = [],
    ): WorkflowExecution {
        $options = $this->buildWorkflowOptions(
            companyId: $version->companyId,
            definitionId: $version->definitionId,
            entityType: $entityType,
            entityId: $entityId,
        );

        $dispatchPayload = [
            'workflow_id' => $options['workflow_id'],
            'task_queue' => $options['task_queue'],
            'id_reuse_policy' => $options['id_reuse_policy'],
            'id_reuse_policy_code' => $options['id_reuse_policy_code'],
            'definition_id' => $version->definitionId,
            'version_no' => $version->versionNo,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'correlation_id' => $envelope->correlationId,
            'causation_depth' => $envelope->depth,
            'operation_id' => $ctx->operationId->value,
            'context' => $context,
        ];

        // S05: Persist durable execution intent BEFORE invoking Temporal RPC.
        $execution = new WorkflowExecution(
            id: UuidV7::generate(),
            companyId: $version->companyId,
            definitionId: $version->definitionId,
            definitionVersion: $version->versionNo,
            entityType: $entityType,
            entityId: $entityId,
            requesterUserId: $ctx->actorUserId->value,
            runtimeBackend: 'temporal',
            externalRunId: null,
            state: 'running',
            causationDepth: $envelope->depth,
            correlationId: $envelope->correlationId,
            context: $context + [
                'temporal_id_reuse_policy' => self::WORKFLOW_ID_REUSE_POLICY,
                'temporal_workflow_id' => $options['workflow_id'],
                'temporal_operation_id' => $ctx->operationId->value,
                'temporal_intent_state' => 'pending_dispatch',
            ],
            startedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
        );
        $execution = $this->executions->save($execution);

        $externalRunId = null;
        $dispatched = $this->dispatchOutsideTransaction(
            operationKind: 'temporal.start',
            sinkName: 'temporal.start_workflow',
            intentPayload: $dispatchPayload + ['execution_id' => $execution->id],
            execution: $execution,
            remoteCall: function () use (&$externalRunId, $dispatchPayload, $options): void {
                if ($this->starterBridge !== null) {
                    $res = ($this->starterBridge)($dispatchPayload);
                    $externalRunId = (string) ($res['run_id'] ?? UuidV7::generate());
                } elseif ($this->temporalClient !== null && method_exists($this->temporalClient, 'start')) {
                    $stub = $this->temporalClient->newUntypedWorkflowStub('FlexCrmDagWorkflow', $options['sdk_options'] ?? $options);
                    $run = $this->temporalClient->start($stub, $dispatchPayload);
                    $externalRunId = method_exists($run, 'getExecution') ? (string) $run->getExecution()->getRunID() : UuidV7::generate();
                } else {
                    $externalRunId = $options['workflow_id'].':'.UuidV7::generate();
                }
            },
        );

        $execution->externalRunId = $externalRunId;
        $execution->context['temporal_intent_state'] = $dispatched ? 'dispatched' : 'queued_after_commit';

        return $this->executions->save($execution);
    }

    #[\NoDiscard]
    public function signalExecution(
        WorkflowExecution $execution,
        string $signalName,
        array $payload,
        OperationContext $ctx,
    ): WorkflowExecution {
        $workflowId = sprintf(
            'flexcrm:%s:%s:%s:%s',
            $execution->companyId,
            $execution->definitionId,
            $execution->entityType,
            $execution->entityId,
        );

        // S05: Persist signal intent before invoking Temporal RPC.
        $intents = is_array($execution->context['temporal_signal_intents'] ?? null)
            ? $execution->context['temporal_signal_intents']
            : [];
        $intents[] = [
            'operation_id' => $ctx->operationId->value,
            'signal_name' => $signalName,
            'status' => 'pending_dispatch',
        ];
        $execution->context['temporal_signal_intents'] = $intents;
        $execution = $this->executions->save($execution);

        $dispatched = $this->dispatchOutsideTransaction(
            operationKind: 'temporal.signal',
            sinkName: 'temporal.signal_workflow',
            intentPayload: [
                'execution_id' => $execution->id,
                'workflow_id' => $workflowId,
                'external_run_id' => $execution->externalRunId,
                'signal_name' => $signalName,
                'payload' => $payload,
                'operation_id' => $ctx->operationId->value,
            ],
            execution: $execution,
            remoteCall: function () use ($workflowId, $execution, $signalName, $payload): void {
                if ($this->signalBridge !== null) {
                    ($this->signalBridge)($workflowId, $signalName, $payload);
                } elseif ($this->temporalClient !== null && method_exists($this->temporalClient, 'newUntypedRunningWorkflowStub')) {
                    $stub = $this->temporalClient->newUntypedRunningWorkflowStub($workflowId, $execution->externalRunId);
                    $stub->signal($signalName, $payload);
                }
            },
        );

        $lastIdx = count($intents) - 1;
        $intents[$lastIdx]['status'] = $dispatched ? 'dispatched' : 'queued_after_commit';
        $execution->context['temporal_signal_intents'] = $intents;
        $execution->context['last_temporal_signal'] = $signalName;

        return $this->executions->save($execution);
    }

    #[\NoDiscard]
    public function cancelExecution(
        WorkflowExecution $execution,
        string $reason,
        OperationContext $ctx,
    ): WorkflowExecution {
        if ($execution->isTerminal()) {
            throw WorkflowsProblems::fromCode('execution_already_terminal', 409, 'Workflow execution is already terminal.');
        }

        $workflowId = sprintf(
            'flexcrm:%s:%s:%s:%s',
            $execution->companyId,
            $execution->definitionId,
            $execution->entityType,
            $execution->entityId,
        );

        // S05: Persist cancel intent before invoking Temporal RPC.
        $execution->context['temporal_cancel_intent'] = [
            'operation_id' => $ctx->operationId->value,
            'reason' => $reason,
            'status' => 'pending_dispatch',
        ];
        $execution = $this->executions->save($execution);

        $dispatched = $this->dispatchOutsideTransaction(
            operationKind: 'temporal.cancel',
            sinkName: 'temporal.cancel_workflow',
            intentPayload: [
                'execution_id' => $execution->id,
                'workflow_id' => $workflowId,
                'external_run_id' => $execution->externalRunId,
                'reason' => $reason,
                'operation_id' => $ctx->operationId->value,
            ],
            execution: $execution,
            remoteCall: function () use ($workflowId, $execution, $reason): void {
                if ($this->cancelBridge !== null) {
                    ($this->cancelBridge)($workflowId, $reason);
                } elseif ($this->temporalClient !== null && method_exists($this->temporalClient, 'newUntypedRunningWorkflowStub')) {
                    $stub = $this->temporalClient->newUntypedRunningWorkflowStub($workflowId, $execution->externalRunId);
                    $stub->cancel();
                }
            },
        );

        $execution->context['temporal_cancel_intent'] = [
            'operation_id' => $ctx->operationId->value,
            'reason' => $reason,
            'status' => $dispatched ? 'dispatched' : 'queued_after_commit',
        ];

        return $this->executions->updateState($execution, 'cancelled', gmdate('Y-m-d\TH:i:s\Z'));
    }

    /**
     * Enforces S04: never perform Temporal network I/O inside an open database transaction.
     *
     * @param array<string, mixed> $intentPayload
     * @param Closure(): void $remoteCall
     */
    private function dispatchOutsideTransaction(
        string $operationKind,
        string $sinkName,
        array $intentPayload,
        WorkflowExecution $execution,
        Closure $remoteCall,
    ): bool {
        if ($this->db !== null && TransactionState::isOpen($this->db)) {
            if ($this->intentEnqueuer !== null) {
                ($this->intentEnqueuer)($operationKind, $intentPayload, $execution);

                return false;
            }

            ExternalIoGuard::assertOutsideTransaction($this->db, $sinkName);
        }

        $remoteCall();

        return true;
    }
}
