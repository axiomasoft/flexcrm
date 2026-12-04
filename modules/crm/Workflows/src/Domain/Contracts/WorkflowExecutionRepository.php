<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;

/**
 * Repository for `workflows.executions` and `workflows.step_tokens`.
 */
interface WorkflowExecutionRepository
{
    public function findById(string $companyId, string $executionId): ?WorkflowExecution;

    public function save(WorkflowExecution $execution): WorkflowExecution;

    public function updateState(WorkflowExecution $execution, string $targetState, ?string $finishedAtIso = null): WorkflowExecution;

    /**
     * Claims the next active token via `FOR UPDATE SKIP LOCKED` in `PgDagWorkflowRuntime`.
     */
    public function claimNextActiveToken(string $companyId, string $executionId): ?StepToken;

    public function saveToken(StepToken $token): StepToken;

    /**
     * @return list<StepToken>
     */
    public function listTokens(string $companyId, string $executionId): array;
}
