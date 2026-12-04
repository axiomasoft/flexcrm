<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;

/**
 * Repository for `workflows.automation_rules`.
 */
interface AutomationRuleRepository
{
    public function findById(string $companyId, string $ruleId): ?AutomationRule;

    /**
     * @return list<AutomationRule>
     */
    public function listByCompany(
        string $companyId,
        ?string $entityType = null,
        ?string $boardId = null,
        ?string $stageId = null,
        ?string $status = null,
        int $limit = 100,
    ): array;

    /**
     * @return list<AutomationRule>
     */
    public function findActiveForTrigger(
        string $companyId,
        string $entityType,
        string $triggerEvent,
        ?string $boardId = null,
        ?string $stageId = null,
    ): array;

    public function save(AutomationRule $rule): AutomationRule;
}
