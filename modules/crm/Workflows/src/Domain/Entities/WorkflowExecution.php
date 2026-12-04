<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

/**
 * Active or completed workflow execution instance (`workflows.executions`).
 */
final class WorkflowExecution
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public readonly string $definitionId,
        public readonly int $definitionVersion,
        public readonly string $entityType,
        public readonly string $entityId,
        public readonly string $requesterUserId,
        public readonly string $runtimeBackend = 'pg_dag',
        public ?string $externalRunId = null,
        public string $state = 'running',
        public int $causationDepth = 0,
        public ?string $correlationId = null,
        public array $context = [],
        public ?string $startedAtIso = null,
        public ?string $finishedAtIso = null,
    ) {}

    #[\NoDiscard]
    public function isTerminal(): bool
    {
        return in_array($this->state, ['completed', 'rejected', 'cancelled', 'failed'], true);
    }
}
