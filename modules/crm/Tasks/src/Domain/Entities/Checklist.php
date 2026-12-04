<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Task checklist aggregate enforcing mandatory Definition-of-Done (DoD) completion.
 */
final readonly class Checklist
{
    /**
     * @param list<ChecklistItem> $items
     */
    public function __construct(
        public string $taskId,
        public string $companyId,
        public array $items = [],
    ) {}

    /**
     * @return list<ChecklistItem>
     */
    #[\NoDiscard]
    public function incompleteMandatoryItems(): array
    {
        $incomplete = [];
        foreach ($this->items as $item) {
            if ($item->isMandatory && ! $item->isCompleted) {
                $incomplete[] = $item;
            }
        }

        return $incomplete;
    }

    public function assertAllMandatoryCompleted(): void
    {
        $incomplete = $this->incompleteMandatoryItems();
        if ($incomplete === []) {
            return;
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.dod_incomplete',
            detail: sprintf(
                'Cannot complete task "%s": %d mandatory DoD checklist item(s) remain incomplete.',
                $this->taskId,
                count($incomplete),
            ),
            context: [
                'task_id' => $this->taskId,
                'incomplete_count' => count($incomplete),
            ],
        );
    }
}
