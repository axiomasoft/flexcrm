<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

/**
 * Execution token for PG DAG (`workflows.step_tokens`, selected via `FOR UPDATE SKIP LOCKED`).
 */
final class StepToken
{
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public readonly string $executionId,
        public readonly ?string $parentTokenId,
        public string $nodeId,
        public string $nodeType,
        public string $status = 'active',
        public int $arrivedBranches = 0,
        public int $expectedBranches = 0,
        public int $fencingToken = 1,
        public ?string $leaseExpiresAtIso = null,
    ) {}
}
