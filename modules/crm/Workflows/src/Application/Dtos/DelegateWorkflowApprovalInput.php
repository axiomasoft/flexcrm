<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class DelegateWorkflowApprovalInput
{
    public function __construct(
        public string $id,
        public string $assignmentId,
        public string $targetUserId,
        public int $version,
    ) {}
}
