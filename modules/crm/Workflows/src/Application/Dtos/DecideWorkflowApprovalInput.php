<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class DecideWorkflowApprovalInput
{
    public function __construct(
        public string $id,
        public string $decision,
        public string $assignmentId,
    ) {}
}
