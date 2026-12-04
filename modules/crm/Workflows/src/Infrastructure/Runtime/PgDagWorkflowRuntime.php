<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;
use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Native PostgreSQL 19 DAG workflow runtime driving `workflows.executions`,
 * `workflows.step_tokens` (`FOR UPDATE SKIP LOCKED`), and `workflows.approval_ballots`.
 */
final readonly class PgDagWorkflowRuntime implements WorkflowRuntime
{
    /**
     * @param (Closure(WorkflowExecution, OperationContext): void)|null $onCompleted
     */
    public function __construct(
        private WorkflowExecutionRepository $executions,
        private ?ApprovalBallotRepository $ballots = null,
        private ?Closure $onCompleted = null,
    ) {}

    public function backendCode(): string
    {
        return 'pg_dag';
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
        $companyId = $version->companyId;
        $executionId = UuidV7::generate();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        $execution = new WorkflowExecution(
            id: $executionId,
            companyId: $companyId,
            definitionId: $version->definitionId,
            definitionVersion: $version->versionNo,
            entityType: $entityType,
            entityId: $entityId,
            requesterUserId: $ctx->actorUserId->value,
            runtimeBackend: 'pg_dag',
            externalRunId: null,
            state: 'running',
            causationDepth: $envelope->depth,
            correlationId: $envelope->correlationId,
            context: $context,
            startedAtIso: $nowIso,
        );

        $this->executions->save($execution);

        $startNodeId = $this->findStartNodeId($version->graphJson);
        $this->executions->saveToken(new StepToken(
            id: UuidV7::generate(),
            companyId: $companyId,
            executionId: $executionId,
            parentTokenId: null,
            nodeId: $startNodeId,
            nodeType: 'start',
            status: 'active',
        ));

        return $this->pumpActiveTokens($execution, $version, $ctx);
    }

    #[\NoDiscard]
    public function signalExecution(
        WorkflowExecution $execution,
        string $signalName,
        array $payload,
        OperationContext $ctx,
    ): WorkflowExecution {
        $execution->context = array_merge($execution->context, ['last_signal' => $signalName, 'signal_payload' => $payload]);
        $targetState = $signalName === 'complete' ? 'completed' : ($signalName === 'reject' ? 'rejected' : 'running');
        $finished = in_array($targetState, ['completed', 'rejected'], true) ? gmdate('Y-m-d\TH:i:s\Z') : null;

        $updated = $this->executions->updateState($execution, $targetState, $finished);
        if ($targetState === 'completed' && $this->onCompleted !== null) {
            ($this->onCompleted)($updated, $ctx);
        }

        return $updated;
    }

    #[\NoDiscard]
    public function cancelExecution(
        WorkflowExecution $execution,
        string $reason,
        OperationContext $ctx,
    ): WorkflowExecution {
        $execution->context = array_merge($execution->context, ['cancel_reason' => $reason]);

        return $this->executions->updateState($execution, 'cancelled', gmdate('Y-m-d\TH:i:s\Z'));
    }

    /**
     * Claims ready tokens using `FOR UPDATE SKIP LOCKED` and advances through DAG nodes.
     */
    #[\NoDiscard]
    public function pumpActiveTokens(
        WorkflowExecution $execution,
        WorkflowDefinitionVersion $version,
        OperationContext $ctx,
    ): WorkflowExecution {
        $nodesById = [];
        foreach ($version->graphJson['nodes'] as $node) {
            $nodesById[(string) $node['id']] = $node;
        }
        $edgesByFrom = [];
        foreach ($version->graphJson['edges'] as $edge) {
            $edgesByFrom[(string) $edge['from']][] = (string) $edge['to'];
        }

        $maxHops = 200;
        for ($hop = 0; $hop < $maxHops; ++$hop) {
            $token = $this->executions->claimNextActiveToken($execution->companyId, $execution->id);
            if ($token === null) {
                break;
            }

            $node = $nodesById[$token->nodeId] ?? ['type' => 'end'];
            $nodeType = (string) ($node['type'] ?? 'end');

            if ($nodeType === 'approval') {
                $token->status = 'waiting';
                $this->executions->saveToken($token);
                $this->seedApprovalBallots($execution, $token->nodeId, $node);

                $stepQuorums = is_array($execution->context['step_quorums'] ?? null)
                    ? $execution->context['step_quorums']
                    : [];
                $stepQuorums[$token->nodeId] = $this->resolveStepQuorumWeight($node);
                $execution->context['step_quorums'] = $stepQuorums;

                return $this->executions->updateState($execution, 'waiting_approval');
            }

            $token->status = 'completed';
            $this->executions->saveToken($token);

            if ($nodeType === 'end') {
                $completed = $this->executions->updateState($execution, 'completed', gmdate('Y-m-d\TH:i:s\Z'));
                if ($this->onCompleted !== null) {
                    ($this->onCompleted)($completed, $ctx);
                }

                return $completed;
            }

            if ($nodeType === 'reject') {
                return $this->executions->updateState($execution, 'rejected', gmdate('Y-m-d\TH:i:s\Z'));
            }

            foreach ($edgesByFrom[$token->nodeId] ?? [] as $nextNodeId) {
                $nextNode = $nodesById[$nextNodeId] ?? ['type' => 'end'];
                $this->executions->saveToken(new StepToken(
                    id: UuidV7::generate(),
                    companyId: $execution->companyId,
                    executionId: $execution->id,
                    parentTokenId: $token->id,
                    nodeId: $nextNodeId,
                    nodeType: (string) ($nextNode['type'] ?? 'end'),
                    status: 'active',
                ));
            }
        }

        return $execution;
    }

    /**
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     */
    private function findStartNodeId(array $graph): string
    {
        foreach ($graph['nodes'] as $node) {
            if (($node['type'] ?? '') === 'start') {
                return (string) $node['id'];
            }
        }

        return (string) ($graph['nodes'][0]['id'] ?? 'start');
    }

    /**
     * @param array<string, mixed> $node
     */
    private function seedApprovalBallots(WorkflowExecution $execution, string $stepKey, array $node): void
    {
        if ($this->ballots === null) {
            return;
        }

        $approvers = is_array($node['approvers'] ?? null) ? $node['approvers'] : [];
        foreach ($approvers as $entry) {
            if (! is_array($entry) || ! is_string($entry['user_id'] ?? null)) {
                continue;
            }
            $this->ballots->save(new ApprovalBallot(
                id: UuidV7::generate(),
                companyId: $execution->companyId,
                executionId: $execution->id,
                stepKey: $stepKey,
                requesterUserId: $execution->requesterUserId,
                approverUserId: $entry['user_id'],
                weight: max(1, (int) ($entry['weight'] ?? 1)),
            ));
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function resolveStepQuorumWeight(array $node): int
    {
        if (isset($node['quorum_weight']) || isset($node['quorum'])) {
            return max(1, (int) ($node['quorum_weight'] ?? $node['quorum']));
        }

        $totalWeight = 0;
        $approvers = is_array($node['approvers'] ?? null) ? $node['approvers'] : [];
        foreach ($approvers as $entry) {
            if (is_array($entry) && is_string($entry['user_id'] ?? null)) {
                $totalWeight += max(1, (int) ($entry['weight'] ?? 1));
            }
        }

        return max(1, $totalWeight);
    }
}
