<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Unified workflow execution runtime seam bridging `PgDagWorkflowRuntime` and `TemporalWorkflowRuntime`.
 */
interface WorkflowRuntime
{
    public function backendCode(): string;

    /**
     * @param array<string, mixed> $context
     */
    #[\NoDiscard]
    public function startExecution(
        WorkflowDefinitionVersion $version,
        string $entityType,
        string $entityId,
        CausationEnvelope $envelope,
        OperationContext $ctx,
        array $context = [],
    ): WorkflowExecution;

    #[\NoDiscard]
    public function signalExecution(
        WorkflowExecution $execution,
        string $signalName,
        array $payload,
        OperationContext $ctx,
    ): WorkflowExecution;

    #[\NoDiscard]
    public function cancelExecution(
        WorkflowExecution $execution,
        string $reason,
        OperationContext $ctx,
    ): WorkflowExecution;
}
