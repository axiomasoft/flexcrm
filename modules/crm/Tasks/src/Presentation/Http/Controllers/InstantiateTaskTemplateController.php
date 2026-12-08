<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Dtos\InstantiateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Template\Actions\InstantiateTaskTemplateAction;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class InstantiateTaskTemplateController
{
    public function __construct(private InstantiateTaskTemplateAction $instantiateTemplate) {}

    /** @return array{root_task_id: string, task_ids: array<string, string>} */
    #[\NoDiscard]
    public function execute(InstantiateTaskTemplateInput $input, OperationContext $context): array
    {
        $projectId = PlanningInputMapper::requireUuid($input->projectId);
        if (preg_match('/\A(?!0000)\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $input->anchorAt) !== 1) {
            throw PlanningInputMapper::invalid();
        }
        $anchor = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $input->anchorAt);
        if ($anchor === false || DateTimeImmutable::getLastErrors() !== false) {
            throw PlanningInputMapper::invalid();
        }

        return $this->instantiateTemplate->execute(strtolower($input->id), $projectId, $anchor);
    }
}
