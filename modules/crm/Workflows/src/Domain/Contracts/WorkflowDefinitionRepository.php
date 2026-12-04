<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinition;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;

/**
 * Repository for `workflows.definitions` and `workflows.definition_versions`.
 */
interface WorkflowDefinitionRepository
{
    public function findById(string $companyId, string $definitionId): ?WorkflowDefinition;

    public function findByCode(string $companyId, string $code): ?WorkflowDefinition;

    /**
     * @return list<WorkflowDefinition>
     */
    public function listActive(string $companyId, ?string $entityType = null, int $limit = 50): array;

    public function findActiveVersion(string $companyId, string $definitionId): ?WorkflowDefinitionVersion;

    public function saveDefinitionWithDraftVersion(
        WorkflowDefinition $definition,
        WorkflowDefinitionVersion $version,
    ): WorkflowDefinitionVersion;
}
