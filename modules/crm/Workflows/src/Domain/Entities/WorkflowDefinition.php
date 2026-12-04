<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

/**
 * Workflow definition header (`workflows.definitions`).
 */
final class WorkflowDefinition
{
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public string $code,
        public string $title,
        public string $entityType,
        public int $activeVersion = 1,
        public string $status = 'active',
    ) {}
}
