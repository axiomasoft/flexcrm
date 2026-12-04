<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;

/**
 * Pure role contract for task recurrence rules (`tasks.tsk_recurrence_rules`).
 */
interface RecurrenceRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $ruleId): ?RecurrenceRule;

    #[\NoDiscard]
    public function findByTaskId(string $companyId, string $taskId): ?RecurrenceRule;

    #[\NoDiscard]
    public function upsertRule(RecurrenceRule $rule): RecurrenceRule;
}
