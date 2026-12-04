<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;

/**
 * Pure role contract for task templates (`tasks.tsk_templates` + `tsk_template_children`).
 */
interface TaskTemplateRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $templateId): ?TaskTemplate;

    #[\NoDiscard]
    public function save(TaskTemplate $template): TaskTemplate;
}
