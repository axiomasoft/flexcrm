<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;

/**
 * Stores and retrieves a task template with its child nodes.
 */
interface TaskTemplateRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $templateId): ?TaskTemplate;

    #[\NoDiscard]
    public function save(TaskTemplate $template): TaskTemplate;
}
